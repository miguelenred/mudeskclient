// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
//
// The Windows service of MuDeskClient's WebSocket service (tools/ws-server.php): a real service of Windows (services.msc
// "MuDeskClient WebSocket", started with Windows, started again by Windows if it fails), never a scheduled task. It runs the
// PHP given in its command line with tools/ws-server.php, in a process group of its own, and stops it the way a console
// program is stopped: Ctrl+Break, which ws-server.php takes as Linux's SIGTERM (each session ends as when its browser
// leaves: audited, its files removed). What PHP says goes to Windows' event log (Application, source "MuDeskClient WebSocket").
// Compiled when it is installed (tools/windows/install-websocket-service.ps1) by the C# compiler of the .NET Framework that
// Windows has: no program of anyone else's, and its source is here to read. C# 5 (that compiler's).
//
//   MuDeskClientWebSocket.exe <php.exe> <ws-server.php> [more arguments for PHP]    (as the service)
//   MuDeskClientWebSocket.exe --console <php.exe> <ws-server.php> [...]              (in this console, to try it: Ctrl+C stops it)
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using System.ServiceProcess;
using System.Text;
using System.Threading;
using Microsoft.Win32.SafeHandles;

namespace MuDesk
{
    public sealed class WebSocketService : ServiceBase
    {
        public const string ServiceId = "MuDeskClientWebSocket";
        public const string Source = "MuDeskClient WebSocket";
        private const int StopWait = 35000;           // ms PHP has to end once told (its sessions have 15 s, see ws-server.php)

        private readonly string[] args;
        private readonly bool console;
        private IntPtr process = IntPtr.Zero;
        private int pid;
        private volatile bool stopping;
        private Thread reader;
        private Thread watcher;
        private readonly object gate = new object();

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
                Say("Usage: MuDeskClientWebSocket.exe [--console] <php.exe> <ws-server.php> [arguments for PHP]: PHP or the script not found", EventLogEntryType.Error, console);
                return 2;
            }
            WebSocketService s = new WebSocketService(rest, console);
            if (!console)
            {
                ServiceBase.Run(s);
                return s.ExitCode;
            }
            ManualResetEvent done = new ManualResetEvent(false);
            Console.CancelKeyPress += delegate (object o, ConsoleCancelEventArgs e)
            {
                e.Cancel = true;                      // (the host ends once PHP did)
                ThreadPool.QueueUserWorkItem(delegate { s.OnStop(); done.Set(); });
            };
            if (!s.Begin())
            {
                return 1;
            }
            s.watcher.Join();
            done.WaitOne(s.stopping ? StopWait + 5000 : 0);
            return s.ExitCode;
        }

        protected override void OnStart(string[] startArgs)
        {
            if (!Begin())
            {
                ExitCode = 1;
                throw new InvalidOperationException("PHP could not be started");
            }
        }

        protected override void OnStop()
        {
            lock (gate)
            {
                if (stopping)
                {
                    return;
                }
                stopping = true;
            }
            if (!console)
            {
                RequestAdditionalTime(StopWait + 5000);
            }
            if (process == IntPtr.Zero)
            {
                return;
            }
            // Ctrl+Break to PHP's process group (only PHP: the spawner and the sessions have groups of their own)
            if (!GenerateConsoleCtrlEvent(CTRL_BREAK_EVENT, (uint)pid))
            {
                Say("Ctrl+Break could not be sent to PHP (error " + Marshal.GetLastWin32Error() + "): it is ended", EventLogEntryType.Warning, console);
                TerminateProcess(process, 1);
            }
            else if (WaitForSingleObject(process, StopWait) != 0)
            {
                Say("PHP did not end within " + (StopWait / 1000) + " s of being told: it is ended", EventLogEntryType.Warning, console);
                TerminateProcess(process, 1);
            }
            if (watcher != null)
            {
                watcher.Join(5000);
            }
        }

        protected override void OnShutdown()
        {
            OnStop();
        }

        /** PHP started (its output read into the event log, its end watched); false when it could not be. */
        private bool Begin()
        {
            // a console of its own (a service has none), shared with PHP: Ctrl+Break is sent through it
            if (!console)
            {
                AllocConsole();
                IntPtr w = GetConsoleWindow();
                if (w != IntPtr.Zero)
                {
                    ShowWindow(w, 0);
                }
            }
            SECURITY_ATTRIBUTES sa = new SECURITY_ATTRIBUTES();
            sa.nLength = Marshal.SizeOf(sa);
            sa.bInheritHandle = true;
            SafeFileHandle rd, wr;
            if (!CreatePipe(out rd, out wr, ref sa, 65536))
            {
                Say("A pipe for PHP's messages could not be made (error " + Marshal.GetLastWin32Error() + ")", EventLogEntryType.Error, console);
                return false;
            }
            SetHandleInformation(rd, HANDLE_FLAG_INHERIT, 0);   // (this end stays here)
            SafeFileHandle nul = CreateFile("NUL", GENERIC_READ, FILE_SHARE_READ | FILE_SHARE_WRITE, ref sa, OPEN_EXISTING, 0, IntPtr.Zero);
            STARTUPINFO si = new STARTUPINFO();
            si.cb = Marshal.SizeOf(si);
            si.dwFlags = STARTF_USESTDHANDLES;
            si.hStdInput = nul.DangerousGetHandle();
            si.hStdOutput = wr.DangerousGetHandle();
            si.hStdError = wr.DangerousGetHandle();
            StringBuilder cmd = new StringBuilder(Quote(args[0]));
            for (int i = 2; i < args.Length; i++)
            {
                cmd.Append(' ').Append(Quote(args[i]));   // (PHP's own arguments first: -c php.ini, -d ...)
            }
            cmd.Append(' ').Append(Quote(args[1]));
            string dir = Path.GetDirectoryName(Path.GetDirectoryName(Path.GetFullPath(args[1])));
            PROCESS_INFORMATION pi;
            bool ok = CreateProcess(null, cmd, IntPtr.Zero, IntPtr.Zero, true, CREATE_NEW_PROCESS_GROUP | CREATE_UNICODE_ENVIRONMENT,
                IntPtr.Zero, dir, ref si, out pi);
            int err = Marshal.GetLastWin32Error();
            wr.Close();                               // (PHP and what it starts hold it: the reader sees its end when they all end)
            nul.Close();
            if (!ok)
            {
                rd.Close();
                Say("PHP could not be started: " + cmd + " (error " + err + ")", EventLogEntryType.Error, console);
                return false;
            }
            CloseHandle(pi.hThread);
            process = pi.hProcess;
            pid = pi.dwProcessId;
            Say("Started: " + cmd + " (process " + pid + ")", EventLogEntryType.Information, console);
            FileStream fs = new FileStream(rd, FileAccess.Read, 4096, false);
            reader = new Thread(delegate ()
            {
                using (StreamReader r = new StreamReader(fs, Encoding.UTF8))
                {
                    string line;
                    while ((line = r.ReadLine()) != null)
                    {
                        if (line.Trim() != "")
                        {
                            Say(line.Length > 8000 ? line.Substring(0, 8000) : line, Kind(line), console);
                        }
                    }
                }
            });
            reader.IsBackground = true;
            reader.Start();
            watcher = new Thread(delegate ()
            {
                WaitForSingleObject(process, INFINITE);
                uint code;
                GetExitCodeProcess(process, out code);
                if (!stopping)
                {
                    // ended on its own: the service stops with an error, and Windows starts it again (its recovery options)
                    Say("PHP ended by itself (exit code " + code + "): the service stops, to be started again by Windows", EventLogEntryType.Error, console);
                    ExitCode = 1;
                    if (!console)
                    {
                        ThreadPool.QueueUserWorkItem(delegate { Stop(); });
                    }
                }
                else
                {
                    Say("Stopped (PHP's exit code " + code + ")", EventLogEntryType.Information, console);
                }
            });
            watcher.IsBackground = true;
            watcher.Start();
            return true;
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

        /** A message to the event log (and the console, when it runs in one); one the log refuses is not fatal. */
        private static void Say(string msg, EventLogEntryType kind, bool console)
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
        private const uint CREATE_NEW_PROCESS_GROUP = 0x200;
        private const uint CREATE_UNICODE_ENVIRONMENT = 0x400;
        private const uint GENERIC_READ = 0x80000000;
        private const uint FILE_SHARE_READ = 1;
        private const uint FILE_SHARE_WRITE = 2;
        private const uint OPEN_EXISTING = 3;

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

        [StructLayout(LayoutKind.Sequential)]
        private struct PROCESS_INFORMATION
        {
            public IntPtr hProcess, hThread;
            public int dwProcessId, dwThreadId;
        }

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool AllocConsole();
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
        private static extern SafeFileHandle CreateFile(string lpFileName, uint dwDesiredAccess, uint dwShareMode, ref SECURITY_ATTRIBUTES lpSecurityAttributes,
            uint dwCreationDisposition, uint dwFlagsAndAttributes, IntPtr hTemplateFile);
        [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool CreateProcess(string lpApplicationName, StringBuilder lpCommandLine, IntPtr lpProcessAttributes, IntPtr lpThreadAttributes,
            bool bInheritHandles, uint dwCreationFlags, IntPtr lpEnvironment, string lpCurrentDirectory, ref STARTUPINFO lpStartupInfo, out PROCESS_INFORMATION lpProcessInformation);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern uint WaitForSingleObject(IntPtr hHandle, uint dwMilliseconds);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetExitCodeProcess(IntPtr hProcess, out uint lpExitCode);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool TerminateProcess(IntPtr hProcess, uint uExitCode);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool CloseHandle(IntPtr hObject);
    }
}
