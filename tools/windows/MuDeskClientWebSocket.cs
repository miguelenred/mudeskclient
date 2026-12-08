// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
//
// The Windows service of MuDeskClient's WebSocket service (tools/ws-server.php): a real service of Windows (services.msc
// "MuDeskClient WebSocket", started with Windows, started again by Windows if it fails), never a scheduled task.
//
// It takes the connections itself, at the address of config.php's websocket_listen (bound so that no other process can take
// that port while it runs), and gives each one to one of its PHPs (tools/ws-server.php --shard, each listening on a port of
// this computer of its own): PHP for Windows waits on 256 sockets at most at once (a limit fixed when PHP is built, not a
// setting), so one PHP takes about a hundred connections; this program starts another PHP when those it has are filling up,
// and stops one that had none for five minutes (one is always kept). So there is no number of connections of its own: it
// takes them while this computer has memory for them, and refuses new ones (as busy: the page goes over HTTP) while little
// is left. Between a connection and its PHP it only passes the bytes, both ways, as they come (it reads nothing in them):
// a buffer of the pool for each piece on its way, none for a connection waiting (thousands of quiet ones hold no memory).
// Each PHP proves it is the one it started: each connection given to it starts with 32 random bytes of this program's, which
// it answers with their HMAC-SHA256 under the secret this program gave it (never the secret itself on a connection).
//
// It stops its PHPs the way a console program is stopped: Ctrl+Break to each one's process group, which ws-server.php takes
// as Linux's SIGTERM (each session ends as when its browser leaves: audited, its files removed). They and every process they
// start (their sessions) are in a job object that ends them all when this program ends, however it ends: none is left
// behind holding a port or a session. What they say goes to Windows' event log (Application, source "MuDeskClient
// WebSocket"), read in bounded pieces and written at a bounded pace.
//
// Compiled when it is installed (tools/windows/install-websocket-service.ps1) by the C# compiler of the .NET Framework that
// Windows has: no program of anyone else's, and its source is here to read. C# 5 (that compiler's).
//
//   MuDeskClientWebSocket.exe <php.exe> <ws-server.php> [more arguments for PHP]    (as the service)
//   MuDeskClientWebSocket.exe --console <php.exe> <ws-server.php> [...]              (in this console, to try it: Ctrl+C stops it)
using System;
using System.Collections.Concurrent;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.ServiceProcess;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using Microsoft.Win32.SafeHandles;

namespace MuDesk
{
    public sealed class WebSocketService : ServiceBase
    {
        public const string ServiceId = "MuDeskClientWebSocket";
        public const string Source = "MuDeskClient WebSocket";
        private const int StopWait = 35000;           // ms the PHPs have to end once told (their sessions have 15 s, see ws-server.php)
        private const int LineMax = 8000;             // characters of one message kept (the rest of its line dropped)
        private const int QueueMax = 1000;            // messages waiting for the event log
        private const int PerWindow = 30;             // messages written in each WindowMs at most (the rest counted, said once)
        private const int WindowMs = 10000;
        private const int ReadyWait = 20000;          // ms a PHP has to say where it listens
        private const int IdleMs = 300000;            // a PHP without connections this long is stopped (not the last one)
        private const int WaitMax = 2048;             // connections waiting for a PHP to start, at most
        private const int WaitMs = 15000;             // ms one may wait for it
        private const int HelloMs = 5000;             // ms a PHP has to answer the challenge of a connection
        private const int AcceptFailsMax = 300;       // connections that could not be taken, in a row, 0.1 s apart: the service fails
        private const int PhpEndedMs = 5000;          // ms a client has to close once its PHP closed its side (then: closed)
        private const int ClientEndedMs = 30000;      // ms a PHP has to close once its client closed its side (it ends the session)
        private const int CrashMax = 5;               // PHPs ending by themselves within CrashMs: the service stops (Windows starts it again)
        private const int CrashMs = 60000;
        private const int Piece = 65536;              // bytes passed at once
        private const int PoolKeep = 512;             // buffers kept for the next pieces (the rest let go)
        private const int ShardsMax = 64;             // PHPs at once, at most (as the Linux service's workers): a local process holding
                                                      // silent connections made it start one after another until memory ran short
        private const long CommitReserve = 256L << 20;   // memory this computer keeps to commit at least (see MemoryLeft)
        private const long MemoryReserve = 64L << 20;    // and free at least

        private readonly string[] args;
        private readonly bool console;
        private IntPtr job = IntPtr.Zero;
        private volatile bool stopping;
        private readonly object gate = new object();
        private readonly List<Shard> shards = new List<Shard>();
        private readonly Queue<KeyValuePair<Socket, DateTime>> waiting = new Queue<KeyValuePair<Socket, DateTime>>();
        private int shardSeq;
        private Shard starting;                       // the PHP being started, if any (one at a time)
        private readonly List<DateTime> crashes = new List<DateTime>();
        private Socket front;
        private string frontAt;
        private Timer chores;
        private readonly ManualResetEvent ended = new ManualResetEvent(false);
        private readonly ConcurrentBag<byte[]> pool = new ConcurrentBag<byte[]>();
        private int pooled;
        private int refused;
        private int halted;
        private int acceptFails;                      // in a row (see AcceptAgain)
        [ThreadStatic] private static bool serving;   // (see Serve)
        private readonly BlockingCollection<KeyValuePair<string, EventLogEntryType>> queue =
            new BlockingCollection<KeyValuePair<string, EventLogEntryType>>(QueueMax);
        private int dropped;

        /** One of its PHPs (tools/ws-server.php --shard). */
        private sealed class Shard
        {
            public int Id;
            public IntPtr Process = IntPtr.Zero;
            public int Pid;
            public int Port;                          // where it listens (127.0.0.1), once it said so
            public int Capacity;                      // the connections it takes at most, as it said
            public int Conns;                         // given to it and not ended
            public byte[] Secret;
            public volatile bool Ready, Gone, Retiring;
            public volatile bool Shut;                // it said it takes no new connection (it ends by itself once its own did)
            public DateTime IdleSince = DateTime.UtcNow;
            public readonly DateTime StartedAt = DateTime.UtcNow;
            public readonly ManualResetEvent Said = new ManualResetEvent(false);   // ready, or gone
            public readonly ManualResetEvent Ended = new ManualResetEvent(false);
            public uint ExitCode;
        }

        public WebSocketService(string[] args, bool console)
        {
            this.args = args;
            this.console = console;
            ServiceName = ServiceId;
            CanStop = true;
            CanShutdown = true;
            AutoLog = false;
        }

        public static int Main(string[] argv)
        {
            bool console = argv.Length > 0 && argv[0] == "--console";
            string[] rest = console ? Sub(argv, 1) : argv;
            if (rest.Length < 2 || !File.Exists(rest[0]) || !File.Exists(rest[1]))
            {
                Write("Usage: MuDeskClientWebSocket.exe [--console] <php.exe> <ws-server.php> [arguments for PHP]: PHP or the script not found", EventLogEntryType.Error, console);
                return 2;
            }
            WebSocketService s = new WebSocketService(rest, console);
            if (!console)
            {
                ServiceBase.Run(s);
                return s.ExitCode;
            }
            Console.CancelKeyPress += delegate (object o, ConsoleCancelEventArgs e)
            {
                e.Cancel = true;                      // (the host ends once its PHPs did)
                ThreadPool.QueueUserWorkItem(delegate { s.OnStop(); });
            };
            if (!s.Begin())
            {
                s.ExitCode = s.stopping ? s.ExitCode : 1;   // (not started: said so, as the service's start does; turned off: 0)
                s.ended.Set();
            }
            s.ended.WaitOne();
            s.queue.CompleteAdding();
            Thread.Sleep(200);
            return s.ExitCode;
        }

        protected override void OnStart(string[] startArgs)
        {
            if (!Begin())
            {
                ExitCode = 1;
                throw new InvalidOperationException("The WebSocket service could not start: see the messages before this one");
            }
        }

        protected override void OnStop()
        {
            if (!console)
            {
                RequestAdditionalTime(StopWait + 5000);
            }
            Halt(false);
            Thread.Sleep(300);                        // (the last messages written)
            ended.Set();
        }

        protected override void OnShutdown()
        {
            OnStop();
        }

        /**
         * The service up: its job, its first PHP (which says the address it stands for), that address taken, connections
         * accepted. False when it cannot be (said in the event log); also when config.php turned it off (then ExitCode 0).
         */
        private bool Begin()
        {
            Thread writer = new Thread(WriteLoop);
            writer.IsBackground = true;
            writer.Start();
            // above normal (not high, not realtime): it only passes bytes on, as fast as both sides take them, and on a busy
            // server each of its wake-ups waited behind the sessions' work (its PHPs stay normal: see Spawn). No privilege needed
            if (!SetPriorityClass(GetCurrentProcess(), ABOVE_NORMAL_PRIORITY_CLASS))
            {
                Say("Its priority could not be raised (error " + Marshal.GetLastWin32Error() + "): it goes on at normal", EventLogEntryType.Warning);
            }
            // a console of its own (a service has none), shared with its PHPs: Ctrl+Break is sent through it
            if (!console)
            {
                AllocConsole();
                IntPtr w = GetConsoleWindow();
                if (w != IntPtr.Zero)
                {
                    ShowWindow(w, 0);
                }
            }
            // the job: its PHPs and all they start end when this program ends (its handle closed, by its end or a crash)
            job = CreateJobObject(IntPtr.Zero, null);
            JOBOBJECT_EXTENDED_LIMIT_INFORMATION info = new JOBOBJECT_EXTENDED_LIMIT_INFORMATION();
            info.BasicLimitInformation.LimitFlags = JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;
            int size = Marshal.SizeOf(info);
            IntPtr buf = Marshal.AllocHGlobal(size);
            Marshal.StructureToPtr(info, buf, false);
            bool limited = job != IntPtr.Zero && SetInformationJobObject(job, JobObjectExtendedLimitInformation, buf, (uint)size);
            Marshal.FreeHGlobal(buf);
            if (!limited)
            {
                Say("A job object for PHP could not be made (error " + Marshal.GetLastWin32Error() + ")", EventLogEntryType.Error);
                return false;
            }
            Shard first = StartShard();
            if (first == null)
            {
                return false;
            }
            first.Said.WaitOne(ReadyWait);
            if (!first.Ready)
            {
                if (first.Gone && first.ExitCode == 0)
                {
                    // ended as done ('websocket' => false in config.php): the service stops, and is not started again
                    Say("PHP ended as done (the WebSocket service turned off in config.php?): the service stops", EventLogEntryType.Information);
                    ExitCode = 0;
                    stopping = true;
                    TerminateJobObject(job, 0);
                    if (!console)
                    {
                        ThreadPool.QueueUserWorkItem(delegate { Stop(); });
                    }
                    else
                    {
                        ended.Set();
                    }
                    return !console;
                }
                Say(first.Gone ? "PHP ended before it listened (exit code " + first.ExitCode + ")"
                    : "PHP did not say it listens within " + (ReadyWait / 1000) + " s", EventLogEntryType.Error);
                TerminateJobObject(job, 1);
                return false;
            }
            IPEndPoint at = EndPointOf(frontAt);
            if (at == null)
            {
                Say("websocket_listen in config.php is not an address and port of this computer: " + frontAt, EventLogEntryType.Error);
                TerminateJobObject(job, 1);
                return false;
            }
            // this computer only: its PHPs are reached from 127.0.0.1, so they take X-Forwarded-For and X-Forwarded-Proto as the web
            // server's in front. Before, another address was only warned of: any client reaching it said any address of its own
            // (past the allowed clients, the limits of an address, the audit)
            if (!IPAddress.IsLoopback(at.Address))
            {
                Say("websocket_listen (" + frontAt + ") must be an address of this computer only (127.0.0.1 or [::1]): the web server in front of the service is the only way to it. Not started.", EventLogEntryType.Error);
                TerminateJobObject(job, 1);
                return false;
            }
            try
            {
                front = new Socket(at.AddressFamily, SocketType.Stream, ProtocolType.Tcp);
                front.ExclusiveAddressUse = true;     // (SO_EXCLUSIVEADDRUSE: no other process takes this port while it runs)
                front.Bind(at);
                front.Listen(512);
            }
            catch (SocketException e)
            {
                Say("Cannot listen on " + frontAt + " (" + e.Message + ")" + Holder(at.Port), EventLogEntryType.Error);
                TerminateJobObject(job, 1);
                return false;
            }
            Say("Taking connections on " + frontAt + ", given to its PHPs (" + first.Capacity + " at most each, another started as they fill up)", EventLogEntryType.Information);
            chores = new Timer(delegate
            {
                try
                {
                    Chores();
                }
                catch (Exception e)                   // (the next round: an exception here would end the program)
                {
                    Say("A periodic check failed (" + e.GetType().Name + ": " + e.Message + ")", EventLogEntryType.Warning);
                }
            }, null, 5000, 5000);
            Accept();
            return true;
        }

        /** Its PHPs stopped (Ctrl+Break, then ended if they do not within StopWait), the port let go; $failed: a failure's stop. Once. */
        private void Halt(bool failed)
        {
            if (Interlocked.Exchange(ref halted, 1) == 1)
            {
                return;
            }
            List<Shard> all;
            lock (gate)
            {
                stopping = true;                      // (nothing more taken: see Accept; its address held until the end)
                while (waiting.Count > 0)
                {
                    try { waiting.Dequeue().Key.Close(); } catch (Exception) { }
                }
                all = new List<Shard>(shards);
            }
            if (chores != null)
            {
                chores.Dispose();
            }
            if (!failed)
            {
                foreach (Shard s in all)
                {
                    // Ctrl+Break to its process group (only that PHP: its spawner and its sessions have groups of their own)
                    if (!s.Gone && (s.Pid == 0 || !GenerateConsoleCtrlEvent(CTRL_BREAK_EVENT, (uint)s.Pid)))
                    {
                        Say("Ctrl+Break could not be sent to PHP " + s.Id + " (error " + Marshal.GetLastWin32Error() + "): it is ended", EventLogEntryType.Warning);
                        Kill(s, 1);
                    }
                }
                DateTime until = DateTime.UtcNow.AddMilliseconds(StopWait);
                foreach (Shard s in all)
                {
                    if (!s.Ended.WaitOne((int)Math.Max(0, (until - DateTime.UtcNow).TotalMilliseconds)))
                    {
                        Say("PHP " + s.Id + " did not end within " + (StopWait / 1000) + " s of being told: it and its sessions are ended", EventLogEntryType.Warning);
                    }
                }
            }
            TerminateJobObject(job, failed ? 1u : 0u);   // (whatever is left of the sessions: none outlives the service)
            lock (gate)
            {
                // its address let go last: before, it was let go first, and for as long as its PHPs took to end (up to
                // StopWait) any process of this computer could take it, and the web server's connections with it
                if (front != null)
                {
                    try { front.Close(); } catch (Exception) { }
                }
            }
            if (!failed)
            {
                Say("Stopped", EventLogEntryType.Information);
            }
        }

        /** PHP $s ended at once, unless it ended already (its handle is closed then: never used after). */
        private void Kill(Shard s, uint code)
        {
            lock (gate)
            {
                if (!s.Gone)
                {
                    TerminateProcess(s.Process, code);
                }
            }
        }

        /** Stops the service as failed (Windows starts it again, see the installer's recovery options). */
        private void Fail(string why)
        {
            lock (gate)
            {
                if (stopping)
                {
                    return;
                }
                stopping = true;
            }
            Say(why + ": the service stops, to be started again by Windows", EventLogEntryType.Error);
            ExitCode = 1;
            Halt(true);
            if (!console)
            {
                ThreadPool.QueueUserWorkItem(delegate { Stop(); });
            }
            else
            {
                ended.Set();
            }
        }

        // ---- the connections

        private void Accept()
        {
            try
            {
                front.BeginAccept(Accepted, null);
            }
            catch (ObjectDisposedException)
            {
            }
            catch (SocketException e)
            {
                AcceptAgain(e);
            }
        }

        /**
         * A connection could not be taken: the next one, 0.1 s later (no memory for sockets now), for 30 s; then the service
         * fails. Before, the first time ended it, and every session with it.
         */
        private void AcceptAgain(SocketException e)
        {
            if (Interlocked.Increment(ref acceptFails) >= AcceptFailsMax)
            {
                Fail("Connections can no longer be taken on " + frontAt + " (" + e.Message + ")");
                return;
            }
            ThreadPool.QueueUserWorkItem(delegate
            {
                Thread.Sleep(100);
                if (!stopping)
                {
                    Accept();
                }
            });
        }

        private void Accepted(IAsyncResult ar)
        {
            Socket client = null;
            try
            {
                client = front.EndAccept(ar);
                Interlocked.Exchange(ref acceptFails, 0);
            }
            catch (ObjectDisposedException)
            {
                return;                               // (stopping)
            }
            catch (SocketException e)
            {
                if (e.SocketErrorCode != SocketError.ConnectionReset)
                {
                    AcceptAgain(e);
                    return;
                }
                // (a connection reset before it was taken: the next one, at once)
            }
            Accept();
            if (client == null)
            {
                return;
            }
            try
            {
                Place(client);
            }
            catch (Exception e)                       // (only this connection: before, whatever failed here ended the program, and
            {                                         // every session with it)
                Say("A connection could not be given to a PHP (" + e.GetType().Name + ": " + e.Message + ")", EventLogEntryType.Warning);
                client.Close();
            }
        }

        /** A new connection given to the least busy of its PHPs, or kept until one has room (started now if needed). */
        private void Place(Socket client)
        {
            try
            {
                client.NoDelay = true;
            }
            catch (SocketException)                   // (reset already, as Windows may say here: its end is seen when it is read)
            {
            }
            if (stopping)
            {
                client.Close();
                return;
            }
            if (!MemoryLeft())
            {
                Refuse(client);
                return;
            }
            Shard s;
            lock (gate)
            {
                s = Pick();
                if (s == null)
                {
                    if (waiting.Count >= WaitMax)
                    {
                        s = null;
                    }
                    else
                    {
                        waiting.Enqueue(new KeyValuePair<Socket, DateTime>(client, DateTime.UtcNow));
                        client = null;
                    }
                }
            }
            Grow();
            if (client == null)
            {
                return;                               // (waiting for a PHP)
            }
            if (s == null)
            {
                Refuse(client);
                return;
            }
            Connect(client, s);
        }

        /** (gate held) The ready PHP with the fewest connections and room for one more (counted), or null. */
        private Shard Pick()
        {
            Shard best = null;
            foreach (Shard s in shards)
            {
                if (s.Ready && !s.Gone && !s.Retiring && !s.Shut && s.Conns < s.Capacity && (best == null || s.Conns < best.Conns))
                {
                    best = s;
                }
            }
            if (best != null)
            {
                Interlocked.Increment(ref best.Conns);
            }
            return best;
        }

        /** Another PHP started when every one it has is three quarters full or more (and this computer has the memory). */
        private void Grow()
        {
            lock (gate)
            {
                if (stopping || starting != null)
                {
                    return;
                }
                foreach (Shard s in shards)
                {
                    if (s.Ready && !s.Gone && !s.Retiring && !s.Shut && s.Conns * 4 < s.Capacity * 3)
                    {
                        return;
                    }
                }
                if (waiting.Count == 0 && shards.Count == 0)
                {
                    return;
                }
            }
            if (MemoryLeft())
            {
                StartShard();
            }
        }

        /**
         * The connections waiting for a PHP given to those with room; those that waited too long refused. Once at a time in
         * each thread: one that cannot be given is let go, which comes back here (with no sockets to be had and many waiting,
         * each inside the one before: the thread's stack ran out, and the program with it).
         */
        private void Serve()
        {
            if (serving)
            {
                return;                               // (the one already running goes round again)
            }
            serving = true;
            try
            {
                while (ServeOnce())
                {
                }
            }
            finally
            {
                serving = false;
            }
        }

        /** One round of Serve: whether a connection was given to a PHP. */
        private bool ServeOnce()
        {
            List<KeyValuePair<Socket, Shard>> go = new List<KeyValuePair<Socket, Shard>>();
            List<Socket> late = new List<Socket>();
            lock (gate)
            {
                while (waiting.Count > 0)
                {
                    if ((DateTime.UtcNow - waiting.Peek().Value).TotalMilliseconds > WaitMs)
                    {
                        late.Add(waiting.Dequeue().Key);
                        continue;
                    }
                    Shard s = Pick();
                    if (s == null)
                    {
                        break;
                    }
                    go.Add(new KeyValuePair<Socket, Shard>(waiting.Dequeue().Key, s));
                }
            }
            foreach (Socket c in late)
            {
                Refuse(c);
            }
            foreach (KeyValuePair<Socket, Shard> p in go)
            {
                Connect(p.Key, p.Value);
            }
            return go.Count > 0;
        }

        /** A connection to PHP $s for client $client: once PHP answered its challenge, the bytes passed both ways. */
        private void Connect(Socket client, Shard s)
        {
            Socket up;
            try
            {
                up = new Socket(AddressFamily.InterNetwork, SocketType.Stream, ProtocolType.Tcp);
                up.NoDelay = true;
            }
            catch (Exception)
            {
                Release(s);                           // (no socket to be had: this client refused as busy)
                Refuse(client);
                return;
            }
            Link link = new Link(this, client, up, s);
            try
            {
                up.BeginConnect(IPAddress.Loopback, s.Port, delegate (IAsyncResult ar)
                {
                    try
                    {
                        up.EndConnect(ar);
                    }
                    catch (Exception)
                    {
                        link.Close();                 // (that PHP is gone: its client goes over HTTP)
                        return;
                    }
                    link.Hello();
                }, null);
            }
            catch (Exception)
            {
                link.Close();
            }
        }

        /** Answered busy (the page goes over HTTP) and closed. */
        private void Refuse(Socket c)
        {
            if (Interlocked.Increment(ref refused) == 1)
            {
                Say("Connections refused as busy: " + (stopping ? "the service is stopping" : "this computer has little memory left (or a PHP could not be started)"), EventLogEntryType.Warning);
            }
            try
            {
                c.Blocking = false;
                c.Send(Encoding.ASCII.GetBytes("HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"));
                c.Shutdown(SocketShutdown.Both);
            }
            catch (Exception)
            {
            }
            c.Close();
        }

        /** A connection given back by PHP $s (ended). */
        private void Release(Shard s)
        {
            if (Interlocked.Decrement(ref s.Conns) == 0)
            {
                s.IdleSince = DateTime.UtcNow;
            }
            Serve();
        }

        /**
         * Whether this computer keeps its reserve: of the memory it can still commit (memory and paging file: once it runs
         * out, programs fail, PHP's among them), the larger of 256 MB and 5 % of all of it; of its memory, the larger of 64 MB
         * and 2 % (below that it would only page). A reserve for its size: a fixed 512 MB refused everything on a small server
         * that had 300 MB free and paged fine.
         */
        private static bool MemoryLeft()
        {
            MEMORYSTATUSEX m = new MEMORYSTATUSEX();
            m.dwLength = (uint)Marshal.SizeOf(m);
            if (!GlobalMemoryStatusEx(ref m))
            {
                return true;                          // (unknown: not refused for it)
            }
            return m.ullAvailPageFile > Math.Max((ulong)CommitReserve, m.ullTotalPageFile / 20) && m.ullAvailPhys > Math.Max((ulong)MemoryReserve, m.ullTotalPhys / 50);
        }

        /**
         * Every 5 s: those waiting too long refused; a PHP being started that has not said where it listens within ReadyWait
         * ended (before, one that hung there kept any other from being started, for good: connections were refused as they
         * filled up); a PHP without connections for IdleMs stopped (never the last).
         */
        private void Chores()
        {
            Serve();
            if (Interlocked.Exchange(ref refused, 0) > 1)
            {
                Say("More connections were refused as busy in the last seconds", EventLogEntryType.Warning);
            }
            Shard hung = null;
            lock (gate)
            {
                if (starting != null && !starting.Ready && (DateTime.UtcNow - starting.StartedAt).TotalMilliseconds > ReadyWait)
                {
                    hung = starting;
                    starting = null;                  // (another may be started; its end is watched as any)
                }
            }
            if (hung != null)
            {
                Say("PHP " + hung.Id + " did not say where it listens within " + (ReadyWait / 1000) + " s: it is ended", EventLogEntryType.Error);
                Kill(hung, 1);
            }
            Shard quiet = null;
            lock (gate)
            {
                int live = 0;
                foreach (Shard s in shards)
                {
                    live += s.Ready && !s.Gone && !s.Retiring && !s.Shut ? 1 : 0;
                }
                foreach (Shard s in shards)
                {
                    if (live > 1 && s.Ready && !s.Gone && !s.Retiring && !s.Shut && s.Conns == 0 && (DateTime.UtcNow - s.IdleSince).TotalMilliseconds > IdleMs)
                    {
                        s.Retiring = true;           // (given nothing more from now)
                        quiet = s;
                        break;
                    }
                }
            }
            if (quiet != null)
            {
                Say("PHP " + quiet.Id + " had no connection for " + (IdleMs / 60000) + " minutes: it is stopped", EventLogEntryType.Information);
                if (!GenerateConsoleCtrlEvent(CTRL_BREAK_EVENT, (uint)quiet.Pid))
                {
                    Kill(quiet, 0);
                }
            }
        }

        /** The bytes of a connection and of its PHP's, passed both ways (each way a Pump). */
        private sealed class Link
        {
            private static readonly RNGCryptoServiceProvider Rng = new RNGCryptoServiceProvider();   // (thread-safe)
            private readonly WebSocketService owner;
            private readonly Socket client, up;
            private readonly Shard shard;
            private int halves, closed;
            private int hello;                        // 0: waiting for the PHP's answer; 1: given in time; 2: not in time (closed)
            private Timer helloTimer;
            private Timer graceTimer;                 // (one way ended: see HalfDone)

            public bool IsUp(Socket s)
            {
                return s == up;
            }

            public Link(WebSocketService owner, Socket client, Socket up, Shard shard)
            {
                this.owner = owner;
                this.client = client;
                this.up = up;
                this.shard = shard;
            }

            /**
             * The PHP's proof, first on its connection: 32 random bytes sent, their HMAC-SHA256 under its secret answered (32
             * bytes); then the bytes go. Another answer, or none in time, ends it: a process of this computer that took its port
             * learns nothing it could answer another with.
             */
            public void Hello()
            {
                byte[] got = new byte[32];
                byte[] nonce = new byte[32];
                byte[] want;
                int have = 0;
                Rng.GetBytes(nonce);
                using (HMACSHA256 mac = new HMACSHA256(shard.Secret))
                {
                    want = mac.ComputeHash(nonce);
                }
                // (one or the other, never both: the timer's call may come after it was disposed, a connection then made
                // was closed by it)
                helloTimer = new Timer(delegate
                {
                    if (Interlocked.CompareExchange(ref hello, 2, 0) == 0)
                    {
                        Close();
                    }
                }, null, HelloMs, Timeout.Infinite);
                AsyncCallback more = null;
                more = delegate (IAsyncResult ar)
                {
                    int n;
                    try
                    {
                        n = up.EndReceive(ar);
                    }
                    catch (Exception)
                    {
                        Close();
                        return;
                    }
                    have += n;
                    if (n == 0)
                    {
                        Close();
                        return;
                    }
                    if (have < 32)
                    {
                        try { up.BeginReceive(got, have, 32 - have, SocketFlags.None, more, null); } catch (Exception) { Close(); }
                        return;
                    }
                    helloTimer.Dispose();
                    int diff = 0;
                    for (int i = 0; i < 32; i++)
                    {
                        diff |= got[i] ^ want[i];
                    }
                    if (diff != 0)
                    {
                        owner.Say("A process of this computer answered on PHP " + shard.Id + "'s port without its secret: that connection is ended", EventLogEntryType.Error);
                        Close();
                        return;
                    }
                    if (Interlocked.CompareExchange(ref hello, 1, 0) != 0)
                    {
                        return;                       // (too late: closed already)
                    }
                    client.Blocking = false;          // (the pumps read what is there without waiting: see Pump)
                    up.Blocking = false;
                    new Pump(owner, this, client, up).Start();
                    new Pump(owner, this, up, client).Start();
                };
                try
                {
                    up.Send(nonce);                   // (32 bytes on a new connection: never waits)
                    up.BeginReceive(got, 0, 32, SocketFlags.None, more, null);
                }
                catch (Exception)
                {
                    Close();
                }
            }

            /**
             * One way ended (its sender closed its side): when both have, the connection is closed; else it is closed anyway
             * after a grace (the other side may never close its own: before, a client that never did kept the connection,
             * and its PHP's place, for ever).
             */
            public void HalfDone(bool fromPhp)
            {
                if (Interlocked.Increment(ref halves) == 2)
                {
                    Close();
                    return;
                }
                Timer t = new Timer(delegate { Close(); }, null, fromPhp ? PhpEndedMs : ClientEndedMs, Timeout.Infinite);
                if (Interlocked.CompareExchange(ref graceTimer, t, null) != null || Volatile.Read(ref closed) == 1)
                {
                    t.Dispose();                      // (one already, or closed meanwhile)
                }
            }

            public void Close()
            {
                if (Interlocked.Exchange(ref closed, 1) == 1)
                {
                    return;
                }
                if (helloTimer != null)
                {
                    helloTimer.Dispose();
                }
                Timer g = Interlocked.Exchange(ref graceTimer, null);
                if (g != null)
                {
                    g.Dispose();
                }
                try { client.Close(); } catch (Exception) { }
                try { up.Close(); } catch (Exception) { }
                owner.Release(shard);
            }
        }

        /**
         * One way of a Link: a read of no bytes waits for some to come (holding no buffer), then what is there is read into a
         * buffer of the pool and sent on at once, without waiting, while the other side takes it so; what it does not take is
         * sent as it takes it (BeginSend), and nothing more is read meanwhile (the slower side sets the pace: nothing piles up
         * here). A piece that filled the buffer is followed by the next read at once (Turn of them at most, then the zero-byte
         * wait again); one that did not means all that was there went: the zero-byte wait, the buffer given back. The end of
         * one way is passed on as such (its sending side closed), as the PHP closes its own when it is done.
         */
        private sealed class Pump
        {
            private const int Turn = 16;              // pieces passed in a row before the zero-byte wait again
            private static readonly byte[] None = new byte[0];
            private readonly WebSocketService owner;
            private readonly Link link;
            private readonly Socket from, to;
            private readonly AsyncCallback ready, sent;
            private byte[] buf;
            private int len, off, left;

            public Pump(WebSocketService owner, Link link, Socket from, Socket to)
            {
                this.owner = owner;
                this.link = link;
                this.from = from;
                this.to = to;
                ready = Ready;                        // (one delegate each, not one per operation)
                sent = Sent;
            }

            public void Start()
            {
                try
                {
                    from.BeginReceive(None, 0, 0, SocketFlags.None, ready, null);
                }
                catch (Exception)
                {
                    link.Close();
                }
            }

            private void Ready(IAsyncResult ar)
            {
                try
                {
                    from.EndReceive(ar);
                }
                catch (Exception)
                {
                    link.Close();
                    return;
                }
                buf = owner.Rent();
                Pass(Turn);
            }

            private void Pass(int turns)
            {
                for (; turns > 0; turns--)
                {
                    SocketError err;
                    int n;
                    try
                    {
                        n = from.Receive(buf, 0, buf.Length, SocketFlags.None, out err);
                    }
                    catch (Exception)
                    {
                        Give();
                        link.Close();
                        return;
                    }
                    if (err == SocketError.WouldBlock)
                    {
                        break;                        // (nothing there after all)
                    }
                    if (err != SocketError.Success)
                    {
                        Give();
                        link.Close();
                        return;
                    }
                    if (n == 0)
                    {
                        Give();
                        try { to.Shutdown(SocketShutdown.Send); } catch (Exception) { }
                        link.HalfDone(link.IsUp(from));
                        return;
                    }
                    int s;
                    try
                    {
                        s = to.Send(buf, 0, n, SocketFlags.None, out err);   // (not blocking: what it takes now)
                    }
                    catch (Exception)
                    {
                        Give();
                        link.Close();
                        return;
                    }
                    if (err == SocketError.WouldBlock)
                    {
                        s = 0;
                    }
                    else if (err != SocketError.Success)
                    {
                        Give();
                        link.Close();
                        return;
                    }
                    if (s < n)
                    {
                        len = n;
                        off = s;
                        left = n == buf.Length ? turns - 1 : 0;
                        Send();                       // (the rest as the other side takes it; nothing read meanwhile)
                        return;
                    }
                    if (n < buf.Length)
                    {
                        break;                        // (all that was there went)
                    }
                }
                Give();
                Start();
            }

            private void Send()
            {
                try
                {
                    to.BeginSend(buf, off, len - off, SocketFlags.None, sent, null);
                }
                catch (Exception)
                {
                    Give();
                    link.Close();
                }
            }

            private void Sent(IAsyncResult ar)
            {
                int n;
                try
                {
                    n = to.EndSend(ar);
                }
                catch (Exception)
                {
                    Give();
                    link.Close();
                    return;
                }
                off += n;
                if (off < len)
                {
                    Send();
                    return;
                }
                if (left > 0)
                {
                    Pass(left);
                    return;
                }
                Give();
                Start();
            }

            private void Give()
            {
                if (buf != null)
                {
                    owner.Return(buf);
                    buf = null;
                }
            }
        }

        private byte[] Rent()
        {
            byte[] b;
            if (pool.TryTake(out b))
            {
                Interlocked.Decrement(ref pooled);
                return b;
            }
            return new byte[Piece];
        }

        private void Return(byte[] b)
        {
            if (Interlocked.Increment(ref pooled) <= PoolKeep)
            {
                pool.Add(b);
            }
            else
            {
                Interlocked.Decrement(ref pooled);   // (let go: the pool keeps PoolKeep at most)
            }
        }

        // ---- its PHPs

        /** Another PHP started in the job (its output read into the event log, its end watched); null when it could not be. */
        private Shard StartShard()
        {
            Shard s = new Shard();
            lock (gate)
            {
                if (stopping || starting != null || shards.Count >= ShardsMax)
                {
                    return null;
                }
                s.Id = ++shardSeq;
                starting = s;
                shards.Add(s);
            }
            s.Secret = new byte[32];
            using (RNGCryptoServiceProvider rng = new RNGCryptoServiceProvider())
            {
                rng.GetBytes(s.Secret);
            }
            bool up = false;
            try
            {
                up = Launch(s);
            }
            catch (Exception e)                       // (no memory for a thread or a pipe: not started; one half started is ended)
            {
                Say("PHP could not be started (" + e.GetType().Name + ": " + e.Message + ")", EventLogEntryType.Error);
                if (s.Process != IntPtr.Zero)
                {
                    TerminateProcess(s.Process, 1);
                }
            }
            if (!up)
            {
                lock (gate)
                {
                    shards.Remove(s);
                    starting = null;
                }
                s.Gone = true;
                s.Said.Set();
                return null;
            }
            return s;
        }

        private bool Launch(Shard s)
        {
            SECURITY_ATTRIBUTES sa = new SECURITY_ATTRIBUTES();
            sa.nLength = Marshal.SizeOf(sa);
            sa.bInheritHandle = true;
            SafeFileHandle rd, wr, inRd, inWr;
            if (!CreatePipe(out rd, out wr, ref sa, 65536))
            {
                Say("A pipe for PHP's messages could not be made (error " + Marshal.GetLastWin32Error() + ")", EventLogEntryType.Error);
                return false;
            }
            if (!CreatePipe(out inRd, out inWr, ref sa, 4096))
            {
                Say("A pipe for PHP's secret could not be made (error " + Marshal.GetLastWin32Error() + ")", EventLogEntryType.Error);
                rd.Close();
                wr.Close();
                return false;
            }
            SetHandleInformation(rd, HANDLE_FLAG_INHERIT, 0);     // (these ends stay here)
            SetHandleInformation(inWr, HANDLE_FLAG_INHERIT, 0);
            // only these two handles go to the new PHP (an explicit list): before, one started when others were running took
            // every handle of this program that could be inherited, the listening socket and the other browsers' connections
            // among them (.NET makes its sockets inheritable), and held them for as long as it lived
            STARTUPINFOEX si = new STARTUPINFOEX();
            si.StartupInfo.cb = Marshal.SizeOf(si);
            si.StartupInfo.dwFlags = STARTF_USESTDHANDLES;
            si.StartupInfo.hStdInput = inRd.DangerousGetHandle();
            si.StartupInfo.hStdOutput = wr.DangerousGetHandle();
            si.StartupInfo.hStdError = wr.DangerousGetHandle();
            IntPtr attrSize = IntPtr.Zero;
            InitializeProcThreadAttributeList(IntPtr.Zero, 1, 0, ref attrSize);
            IntPtr attrs = Marshal.AllocHGlobal(attrSize);
            IntPtr handles = Marshal.AllocHGlobal(2 * IntPtr.Size);
            Marshal.WriteIntPtr(handles, 0, inRd.DangerousGetHandle());
            Marshal.WriteIntPtr(handles, IntPtr.Size, wr.DangerousGetHandle());
            bool made = attrSize != IntPtr.Zero && InitializeProcThreadAttributeList(attrs, 1, 0, ref attrSize);
            bool listed = made && UpdateProcThreadAttribute(attrs, 0, (IntPtr)PROC_THREAD_ATTRIBUTE_HANDLE_LIST, handles, (IntPtr)(2 * IntPtr.Size), IntPtr.Zero, IntPtr.Zero);
            si.lpAttributeList = attrs;
            StringBuilder cmd = new StringBuilder(Quote(args[0]));
            for (int i = 2; i < args.Length; i++)
            {
                cmd.Append(' ').Append(Quote(args[i]));   // (PHP's own arguments first: -c php.ini)
            }
            cmd.Append(' ').Append(Quote(args[1])).Append(" --shard");
            // its working folder PHP's own (only the administrators change it): never the application's, where a library looked
            // for by a relative name could be put
            string dir = Path.GetDirectoryName(Path.GetFullPath(args[0]));
            PROCESS_INFORMATION pi = new PROCESS_INFORMATION();
            bool ok = listed && CreateProcess(null, cmd, IntPtr.Zero, IntPtr.Zero, true,
                CREATE_NEW_PROCESS_GROUP | CREATE_UNICODE_ENVIRONMENT | CREATE_SUSPENDED | EXTENDED_STARTUPINFO_PRESENT | NORMAL_PRIORITY_CLASS, IntPtr.Zero, dir, ref si, out pi);
            int err = Marshal.GetLastWin32Error();
            if (made)
            {
                DeleteProcThreadAttributeList(attrs);   // (only a list that was made: never one whose making failed)
            }
            Marshal.FreeHGlobal(attrs);
            Marshal.FreeHGlobal(handles);
            wr.Close();                               // (PHP and what it starts hold it: the reader sees its end when they all end)
            inRd.Close();
            if (!ok)
            {
                rd.Close();
                inWr.Close();
                Say("PHP could not be started: " + cmd + " (error " + err + ")", EventLogEntryType.Error);
                return false;
            }
            if (!AssignProcessToJobObject(job, pi.hProcess))
            {
                Say("PHP could not be put in its job (error " + Marshal.GetLastWin32Error() + "): not started", EventLogEntryType.Error);
                TerminateProcess(pi.hProcess, 1);
                CloseHandle(pi.hThread);
                CloseHandle(pi.hProcess);
                rd.Close();
                inWr.Close();
                return false;
            }
            s.Process = pi.hProcess;
            s.Pid = pi.dwProcessId;
            ResumeThread(pi.hThread);
            CloseHandle(pi.hThread);
            // its secret on its standard input (never in its command line, which any process of this computer can read)
            try
            {
                using (FileStream secret = new FileStream(inWr, FileAccess.Write, 1, false))
                {
                    byte[] line = Encoding.ASCII.GetBytes(Hex(s.Secret) + "\n");
                    secret.Write(line, 0, line.Length);
                    secret.Flush();
                }
            }
            catch (IOException)
            {
                // (it ended already: its end is watched below)
            }
            Say("PHP " + s.Id + " started (process " + s.Pid + ")", EventLogEntryType.Information);
            FileStream fs = new FileStream(rd, FileAccess.Read, 4096, false);
            Thread reader = new Thread(delegate () { ReadLoop(fs, s); });
            reader.IsBackground = true;
            reader.Start();
            Thread watcher = new Thread(delegate () { Watch(s); });
            watcher.IsBackground = true;
            watcher.Start();
            return true;
        }

        private static readonly Regex Listening = new Regex(@"listening on 127\.0\.0\.1:(\d{1,5}) for its service at (\S+), (\d{1,6}) connections at most$");

        /** What PHP $s says, line by line, each cut at LineMax characters; its line saying where it listens makes it ready. */
        private void ReadLoop(FileStream fs, Shard s)
        {
            byte[] buf = new byte[4096];
            MemoryStream line = new MemoryStream();
            bool cut = false;
            int n;
            try
            {
                while ((n = fs.Read(buf, 0, buf.Length)) > 0)
                {
                    for (int i = 0; i < n; i++)
                    {
                        if (buf[i] == (byte)'\n')
                        {
                            Line(line, cut, s);
                            line.SetLength(0);
                            cut = false;
                        }
                        else if (line.Length < LineMax * 3)   // (UTF-8: up to 3 bytes a character of the first LineMax)
                        {
                            line.WriteByte(buf[i]);
                        }
                        else
                        {
                            cut = true;
                        }
                    }
                }
            }
            catch (IOException)
            {
            }
            if (line.Length > 0)
            {
                Line(line, cut, s);
            }
        }

        private void Line(MemoryStream bytes, bool cut, Shard s)
        {
            string text = Encoding.UTF8.GetString(bytes.GetBuffer(), 0, (int)bytes.Length).TrimEnd('\r');
            if (text.Trim().Length == 0)
            {
                return;
            }
            if (s.Ready && !s.Shut && text.StartsWith("MuDeskClient WebSocket: its sessions' spawner ended: no new connection is taken", StringComparison.Ordinal))
            {
                s.Shut = true;                        // (none given to it from now: it ends once its own did, see Watch)
                Grow();
            }
            Match m = s.Ready || s.Gone ? null : Listening.Match(text);
            if (m != null && m.Success)
            {
                int port = int.Parse(m.Groups[1].Value);
                int cap = int.Parse(m.Groups[3].Value);
                if (port > 0 && port < 65536 && cap > 0)
                {
                    lock (gate)
                    {
                        s.Port = port;
                        s.Capacity = cap;
                        frontAt = frontAt ?? m.Groups[2].Value;
                        s.Ready = true;
                        if (starting == s)
                        {
                            starting = null;
                        }
                    }
                    s.Said.Set();
                    Serve();
                }
            }
            if (text.Length > LineMax || cut)
            {
                text = (text.Length > LineMax ? text.Substring(0, LineMax) : text) + " [cut]";
            }
            Say("PHP " + s.Id + ": " + text, Kind(text));
        }

        /** PHP $s ended: let go; one that ended by itself said so, and started again if it was the last (too many: the service fails). */
        private void Watch(Shard s)
        {
            WaitForSingleObject(s.Process, INFINITE);
            uint code;
            GetExitCodeProcess(s.Process, out code);
            s.ExitCode = code;
            bool last;
            lock (gate)
            {
                s.Gone = true;
                CloseHandle(s.Process);
                s.Process = IntPtr.Zero;
                shards.Remove(s);
                if (starting == s)
                {
                    starting = null;
                }
                last = shards.Count == 0;
            }
            s.Said.Set();
            s.Ended.Set();
            if (stopping)
            {
                return;
            }
            if (s.Retiring)
            {
                Say("PHP " + s.Id + " stopped (exit code " + code + ")", EventLogEntryType.Information);
                return;
            }
            if (code == 0)
            {
                // ended as done: the first one before it listened, see Begin; once the service is up, turned off in
                // config.php ('websocket' => false, looked at by each PHP once a second: each ends once its sessions did,
                // one started meanwhile at once). The last one gone, the service stops, as done (not started again);
                // before, each was said to have ended by itself and started again
                if (last && front != null)
                {
                    Say("PHP " + s.Id + " ended as done (the WebSocket service turned off in config.php?): the service stops", EventLogEntryType.Information);
                    ExitCode = 0;
                    stopping = true;
                    if (!console)
                    {
                        ThreadPool.QueueUserWorkItem(delegate { Stop(); });
                    }
                    else
                    {
                        ended.Set();
                    }
                }
                return;
            }
            Say("PHP " + s.Id + " ended by itself (exit code " + code + ")", EventLogEntryType.Error);
            lock (gate)
            {
                crashes.Add(DateTime.UtcNow);
                crashes.RemoveAll(delegate (DateTime t) { return (DateTime.UtcNow - t).TotalMilliseconds > CrashMs; });
                if (crashes.Count < CrashMax)
                {
                    last = last || waiting.Count > 0;
                }
                else
                {
                    last = false;
                    ThreadPool.QueueUserWorkItem(delegate { Fail(CrashMax + " of its PHPs ended by themselves within " + (CrashMs / 1000) + " s"); });
                }
            }
            if (last && front != null)
            {
                StartShard();                         // (one is always there for the next connection)
            }
            Serve();
        }

        // ---- the event log

        /** A message for the event log: queued (never waits: PHP's own writing never stalls on the log); counted when the queue is full. */
        private void Say(string msg, EventLogEntryType kind)
        {
            if (console)
            {
                Console.Error.WriteLine(msg);
                return;
            }
            if (!queue.TryAdd(new KeyValuePair<string, EventLogEntryType>(msg, kind)))
            {
                Interlocked.Increment(ref dropped);
            }
        }

        /** The event log written at most PerWindow messages each WindowMs; those dropped said in one message. */
        private void WriteLoop()
        {
            DateTime start = DateTime.UtcNow;
            int written = 0;
            foreach (KeyValuePair<string, EventLogEntryType> m in queue.GetConsumingEnumerable())
            {
                if ((DateTime.UtcNow - start).TotalMilliseconds > WindowMs)
                {
                    int lost = Interlocked.Exchange(ref dropped, 0);
                    if (lost > 0)
                    {
                        Write(lost + " messages of PHP were not written (too many at once)", EventLogEntryType.Warning, false);
                    }
                    start = DateTime.UtcNow;
                    written = 0;
                }
                if (written >= PerWindow)
                {
                    Interlocked.Increment(ref dropped);
                    continue;
                }
                written++;
                Write(m.Key, m.Value, false);
            }
        }

        private static EventLogEntryType Kind(string line)
        {
            string l = line.ToLowerInvariant();
            if (l.Contains("fatal") || l.Contains("cannot") || l.Contains("could not") || l.Contains("error"))
            {
                return EventLogEntryType.Error;
            }
            return l.Contains("warning") || l.Contains("did not") ? EventLogEntryType.Warning : EventLogEntryType.Information;
        }

        /** One message to the event log (or the console); one the log refuses is not fatal. */
        private static void Write(string msg, EventLogEntryType kind, bool console)
        {
            if (console)
            {
                Console.Error.WriteLine(msg);
                return;
            }
            try
            {
                EventLog.WriteEntry(Source, msg, kind);
            }
            catch (Exception)
            {
            }
        }

        // ---- helpers

        /** websocket_listen's address and port (127.0.0.1:8091, [::1]:8091, localhost:8091, 0.0.0.0:8091), or null. */
        private static IPEndPoint EndPointOf(string at)
        {
            if (at == null)
            {
                return null;
            }
            int colon = at.LastIndexOf(':');
            int port;
            if (colon < 0 || !int.TryParse(at.Substring(colon + 1), out port) || port < 1 || port > 65535)
            {
                return null;
            }
            string host = at.Substring(0, colon).Trim('[', ']');
            IPAddress ip;
            if (host == "" || host == "*")
            {
                ip = IPAddress.Any;
            }
            else if (host.Equals("localhost", StringComparison.OrdinalIgnoreCase))
            {
                ip = IPAddress.Loopback;
            }
            else if (!IPAddress.TryParse(host, out ip))
            {
                return null;
            }
            return new IPEndPoint(ip, port);
        }

        /** Which process holds TCP port $port of this computer (for the message of a port taken), or "". */
        private static string Holder(int port)
        {
            int size = 0;
            GetExtendedTcpTable(IntPtr.Zero, ref size, false, 2, TCP_TABLE_OWNER_PID_ALL, 0);
            IntPtr table = Marshal.AllocHGlobal(size);
            try
            {
                if (GetExtendedTcpTable(table, ref size, false, 2, TCP_TABLE_OWNER_PID_ALL, 0) != 0)
                {
                    return "";
                }
                int rows = Marshal.ReadInt32(table);
                for (int i = 0; i < rows; i++)
                {
                    IntPtr row = new IntPtr(table.ToInt64() + 4 + i * 24);   // MIB_TCPROW_OWNER_PID: 6 DWORDs
                    int state = Marshal.ReadInt32(row);
                    int local = Marshal.ReadInt32(row, 8);
                    int pid = Marshal.ReadInt32(row, 20);
                    if (state == 2 && ((local & 0xFF) << 8 | (local >> 8) & 0xFF) == port)   // (LISTEN; the port in network order)
                    {
                        string name = "";
                        try { name = Process.GetProcessById(pid).ProcessName; } catch (Exception) { }
                        return ": process " + pid + (name != "" ? " (" + name + ")" : "") + " holds that port";
                    }
                }
            }
            finally
            {
                Marshal.FreeHGlobal(table);
            }
            return "";
        }

        private static string Hex(byte[] b)
        {
            StringBuilder s = new StringBuilder(b.Length * 2);
            foreach (byte x in b)
            {
                s.Append(x.ToString("x2"));
            }
            return s.ToString();
        }

        private static string Quote(string a)
        {
            if (a.Length > 0 && a.IndexOfAny(new char[] { ' ', '\t', '"' }) < 0)
            {
                return a;
            }
            StringBuilder b = new StringBuilder("\"");
            int slashes = 0;
            foreach (char c in a)
            {
                if (c == '\\')
                {
                    slashes++;
                    continue;
                }
                b.Append('\\', c == '"' ? slashes * 2 + 1 : slashes);
                slashes = 0;
                b.Append(c);
            }
            b.Append('\\', slashes * 2);
            return b.Append('"').ToString();
        }

        private static string[] Sub(string[] a, int from)
        {
            List<string> l = new List<string>();
            for (int i = from; i < a.Length; i++)
            {
                l.Add(a[i]);
            }
            return l.ToArray();
        }

        // ---- Windows
        private const uint CTRL_BREAK_EVENT = 1;
        private const uint INFINITE = 0xFFFFFFFF;
        private const uint HANDLE_FLAG_INHERIT = 1;
        private const int STARTF_USESTDHANDLES = 0x100;
        private const uint CREATE_SUSPENDED = 0x4;
        private const uint NORMAL_PRIORITY_CLASS = 0x20;
        private const uint ABOVE_NORMAL_PRIORITY_CLASS = 0x8000;
        private const uint CREATE_NEW_PROCESS_GROUP = 0x200;
        private const uint CREATE_UNICODE_ENVIRONMENT = 0x400;
        private const uint EXTENDED_STARTUPINFO_PRESENT = 0x80000;
        private const int PROC_THREAD_ATTRIBUTE_HANDLE_LIST = 0x20002;
        private const int JobObjectExtendedLimitInformation = 9;
        private const uint JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE = 0x2000;
        private const int TCP_TABLE_OWNER_PID_ALL = 5;

        [StructLayout(LayoutKind.Sequential)]
        private struct SECURITY_ATTRIBUTES
        {
            public int nLength;
            public IntPtr lpSecurityDescriptor;
            public bool bInheritHandle;
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct STARTUPINFO
        {
            public int cb;
            public string lpReserved, lpDesktop, lpTitle;
            public int dwX, dwY, dwXSize, dwYSize, dwXCountChars, dwYCountChars, dwFillAttribute, dwFlags;
            public short wShowWindow, cbReserved2;
            public IntPtr lpReserved2, hStdInput, hStdOutput, hStdError;
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct STARTUPINFOEX
        {
            public STARTUPINFO StartupInfo;
            public IntPtr lpAttributeList;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct PROCESS_INFORMATION
        {
            public IntPtr hProcess, hThread;
            public int dwProcessId, dwThreadId;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct JOBOBJECT_BASIC_LIMIT_INFORMATION
        {
            public long PerProcessUserTimeLimit, PerJobUserTimeLimit;
            public uint LimitFlags;
            public UIntPtr MinimumWorkingSetSize, MaximumWorkingSetSize;
            public uint ActiveProcessLimit;
            public UIntPtr Affinity;
            public uint PriorityClass, SchedulingClass;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct IO_COUNTERS
        {
            public ulong ReadOperationCount, WriteOperationCount, OtherOperationCount, ReadTransferCount, WriteTransferCount, OtherTransferCount;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct JOBOBJECT_EXTENDED_LIMIT_INFORMATION
        {
            public JOBOBJECT_BASIC_LIMIT_INFORMATION BasicLimitInformation;
            public IO_COUNTERS IoInfo;
            public UIntPtr ProcessMemoryLimit, JobMemoryLimit, PeakProcessMemoryUsed, PeakJobMemoryUsed;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct MEMORYSTATUSEX
        {
            public uint dwLength, dwMemoryLoad;
            public ulong ullTotalPhys, ullAvailPhys, ullTotalPageFile, ullAvailPageFile, ullTotalVirtual, ullAvailVirtual, ullAvailExtendedVirtual;
        }

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool AllocConsole();
        [DllImport("kernel32.dll")]
        private static extern IntPtr GetCurrentProcess();
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetPriorityClass(IntPtr hProcess, uint dwPriorityClass);
        [DllImport("kernel32.dll")]
        private static extern IntPtr GetConsoleWindow();
        [DllImport("user32.dll")]
        private static extern bool ShowWindow(IntPtr hWnd, int nCmdShow);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GenerateConsoleCtrlEvent(uint dwCtrlEvent, uint dwProcessGroupId);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool CreatePipe(out SafeFileHandle hReadPipe, out SafeFileHandle hWritePipe, ref SECURITY_ATTRIBUTES lpPipeAttributes, int nSize);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetHandleInformation(SafeHandle hObject, uint dwMask, uint dwFlags);
        [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool CreateProcess(string lpApplicationName, StringBuilder lpCommandLine, IntPtr lpProcessAttributes, IntPtr lpThreadAttributes,
            bool bInheritHandles, uint dwCreationFlags, IntPtr lpEnvironment, string lpCurrentDirectory, ref STARTUPINFOEX lpStartupInfo, out PROCESS_INFORMATION lpProcessInformation);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool InitializeProcThreadAttributeList(IntPtr lpAttributeList, int dwAttributeCount, int dwFlags, ref IntPtr lpSize);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool UpdateProcThreadAttribute(IntPtr lpAttributeList, uint dwFlags, IntPtr attribute, IntPtr lpValue, IntPtr cbSize, IntPtr lpPreviousValue, IntPtr lpReturnSize);
        [DllImport("kernel32.dll")]
        private static extern void DeleteProcThreadAttributeList(IntPtr lpAttributeList);
        [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern IntPtr CreateJobObject(IntPtr lpJobAttributes, string lpName);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetInformationJobObject(IntPtr hJob, int infoClass, IntPtr lpInfo, uint cbInfo);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool AssignProcessToJobObject(IntPtr hJob, IntPtr hProcess);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool TerminateJobObject(IntPtr hJob, uint uExitCode);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern uint ResumeThread(IntPtr hThread);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern uint WaitForSingleObject(IntPtr hHandle, uint dwMilliseconds);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetExitCodeProcess(IntPtr hProcess, out uint lpExitCode);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool TerminateProcess(IntPtr hProcess, uint uExitCode);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool CloseHandle(IntPtr hObject);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GlobalMemoryStatusEx(ref MEMORYSTATUSEX lpBuffer);
        [DllImport("iphlpapi.dll", SetLastError = true)]
        private static extern uint GetExtendedTcpTable(IntPtr pTcpTable, ref int dwOutBufLen, bool sort, int ipVersion, int tblClass, uint reserved);
    }
}
