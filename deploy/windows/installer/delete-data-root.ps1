<#
.SYNOPSIS
    Deletes what Tabularr stored in its data root, and reports what it left.

.DESCRIPTION
    Setup and the uninstaller run this copy from their temporary folder when the person asks for
    all data to be deleted, after the app has been removed.

    It deletes a file only when its folder and its name are Tabularr's, and a folder only when
    nothing is left in it. Any other file stays, so a data root that holds something else, or that
    leads to a folder other programs use, keeps it.

    It follows the data root when that is a link, and a link in place of one of the data root's
    own folders, such as databases, to what Tabularr stored where it leads. It follows no other
    link. An administrator must own the link, and the folder it leads to must carry the entries
    Setup's close gives one. A link made since the last Setup leads to a folder without them, and is
    followed only when nobody but administrators and the app could have changed it, it leads there
    without another link, and the folder is one whose files have names of Tabularr's alone. A link
    it follows goes once the folder it leads to is empty and gone.

    Each folder is opened without following a link, and everything in it is opened through that
    folder's handle, a link's owner, entries, and target included. An account that swaps a folder
    for a link meanwhile cannot lead this anywhere else.

    -Report names a file for what was left, one path a line. It exits 0 when nothing was left, 3
    when something was, and 1 when it could not run.

.PARAMETER DataDir
    The data root.

.PARAMETER Report
    The file the lines for the person go to.
#>
param(
    [string] $DataDir = '',
    [string] $Report = ''
)

# lock-data-root.ps1 reads links. Setup extracts it under the second name, and the uninstaller
# copies it under the same one.
foreach ($name in @('setup-lock-data-root.ps1', 'lock-data-root.ps1')) {
    $lockScript = Join-Path $PSScriptRoot $name
    if (Test-Path -LiteralPath $lockScript) {
        $wantedDataDir = $DataDir
        $wantedReport = $Report
        . $lockScript
        $DataDir = $wantedDataDir
        $Report = $wantedReport
        break
    }
}

# A folder held open by a handle that never follows a link, and what may be done in it. Every
# child is opened relative to that handle.
$TabularrDataFolderSource = @'
using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32.SafeHandles;

public sealed class TabularrDataEntry
{
    public string Name;
    public bool IsFolder;
    public bool IsLink;
}

public sealed class TabularrDataLink
{
    public string Target;
    public bool Mounted;
    public byte[] Security;
}

public sealed class TabularrDataFolder : IDisposable
{
    [StructLayout(LayoutKind.Sequential)]
    private struct UnicodeString { public ushort Length; public ushort MaximumLength; public IntPtr Buffer; }

    [StructLayout(LayoutKind.Sequential)]
    private struct ObjectAttributes { public int Length; public IntPtr Root; public IntPtr Name; public uint Attributes; public IntPtr Descriptor; public IntPtr Quality; }

    [StructLayout(LayoutKind.Sequential)]
    private struct IoStatus { public IntPtr Status; public IntPtr Information; }

    [DllImport("ntdll.dll")]
    private static extern int NtOpenFile(out SafeFileHandle handle, uint access, ref ObjectAttributes attributes, out IoStatus status, uint share, uint options);

    [DllImport("ntdll.dll")]
    private static extern int RtlNtStatusToDosError(int status);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern SafeFileHandle CreateFileW(string name, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern uint GetFinalPathNameByHandleW(SafeFileHandle handle, StringBuilder buffer, uint length, uint flags);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool GetFileInformationByHandleEx(SafeFileHandle handle, int type, IntPtr buffer, uint length);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool SetFileInformationByHandle(SafeFileHandle handle, int type, IntPtr buffer, uint length);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool ReadFile(SafeFileHandle handle, byte[] buffer, int length, out int read, IntPtr overlapped);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool DeviceIoControl(SafeFileHandle handle, uint code, IntPtr input, int inputLength, byte[] output, int outputLength, out int returned, IntPtr overlapped);

    [DllImport("advapi32.dll", SetLastError = true)]
    private static extern bool GetKernelObjectSecurity(SafeFileHandle handle, uint information, byte[] descriptor, int length, out int needed);

    private const uint ReadControl = 0x20000, Delete = 0x10000, Synchronize = 0x100000, ReadAttributes = 0x80, WriteAttributes = 0x100, ListOrRead = 1;
    private const uint Link = 0x400, Folder = 0x10;

    private SafeFileHandle handle;

    private TabularrDataFolder(SafeFileHandle opened) { handle = opened; }

    public void Dispose() { handle.Dispose(); }

    // Opens the folder -Path, which must be where -Landing, a final path, is and no link itself.
    public static TabularrDataFolder Open(string path, string landing)
    {
        SafeFileHandle opened = CreateFileW(path, ReadControl | Synchronize | ReadAttributes | ListOrRead, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero);
        if (opened.IsInvalid) { throw new Win32Exception(); }
        TabularrDataFolder folder = new TabularrDataFolder(opened);
        try
        {
            uint attributes = Attributes(opened);
            if ((attributes & Link) != 0 || (attributes & Folder) == 0) { throw new InvalidOperationException("it is not a plain folder"); }
            StringBuilder buffer = new StringBuilder(32768);
            uint length = GetFinalPathNameByHandleW(opened, buffer, (uint) buffer.Capacity, 0);
            string final = length == 0 || length >= buffer.Capacity ? "" : buffer.ToString();
            if (final.StartsWith(@"\\?\UNC\")) { final = @"\\" + final.Substring(8); }
            else if (final.StartsWith(@"\\?\") && final.Length > 6 && final[5] == ':') { final = final.Substring(4); }
            if (!string.Equals(final.TrimEnd('\\'), landing.TrimEnd('\\'), StringComparison.OrdinalIgnoreCase)) { throw new InvalidOperationException("it leads to another folder now"); }
            return folder;
        }
        catch
        {
            folder.Dispose();
            throw;
        }
    }

    // Opens a child folder that is no link.
    public TabularrDataFolder OpenFolder(string name)
    {
        SafeFileHandle opened = OpenChild(name, Synchronize | ReadAttributes | ListOrRead, true);
        if ((Attributes(opened) & Link) != 0)
        {
            opened.Dispose();
            throw new InvalidOperationException("it became a link");
        }
        return new TabularrDataFolder(opened);
    }

    public List<TabularrDataEntry> List()
    {
        List<TabularrDataEntry> entries = new List<TabularrDataEntry>();
        const int size = 65536;
        IntPtr buffer = Marshal.AllocHGlobal(size);
        try
        {
            // FileFullDirectoryRestartInfo, then FileFullDirectoryInfo until nothing is left.
            for (int type = 15; GetFileInformationByHandleEx(handle, type, buffer, size); type = 14)
            {
                IntPtr at = buffer;
                while (true)
                {
                    int next = Marshal.ReadInt32(at, 0);
                    uint attributes = (uint) Marshal.ReadInt32(at, 56);
                    int length = Marshal.ReadInt32(at, 60);
                    // The reparse tag of a link, in the place of the size of its extended attributes.
                    uint tag = (uint) Marshal.ReadInt32(at, 64);
                    string name = Marshal.PtrToStringUni(new IntPtr(at.ToInt64() + 68), length / 2);
                    if (name != "." && name != "..")
                    {
                        TabularrDataEntry entry = new TabularrDataEntry();
                        entry.Name = name;
                        entry.IsFolder = (attributes & Folder) != 0;
                        // A file whose reparse tag names no other place, such as a Unix socket, is a plain file.
                        entry.IsLink = (attributes & Link) != 0 && (entry.IsFolder || (tag & 0x20000000) != 0);
                        entries.Add(entry);
                    }
                    if (next == 0) { break; }
                    at = new IntPtr(at.ToInt64() + next);
                }
            }
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
        return entries;
    }

    // The first bytes of a child file, or none when it cannot be read.
    public byte[] Head(string name, int length)
    {
        try
        {
            using (SafeFileHandle file = OpenChild(name, Synchronize | ReadAttributes | ListOrRead, false))
            {
                byte[] buffer = new byte[length];
                int read;
                if (!ReadFile(file, buffer, length, out read, IntPtr.Zero)) { return new byte[0]; }
                Array.Resize(ref buffer, read);
                return buffer;
            }
        }
        catch (Win32Exception)
        {
            return new byte[0];
        }
    }

    // Deletes a child file, or a child folder that is empty, and a link itself rather than what it
    // names. Returns '' or why it could not.
    public string DeleteChild(string name, bool folder)
    {
        try
        {
            using (SafeFileHandle child = OpenChild(name, Delete | Synchronize | ReadAttributes | WriteAttributes, folder))
            {
                return DeleteOpened(child);
            }
        }
        catch (Win32Exception error)
        {
            return error.Message;
        }
    }

    // Deletes this folder when it is empty, through the same handle's object opened once more to
    // delete, so that a program whose current folder it is stops this step alone. Returns '' or why
    // it could not.
    public string DeleteSelf() { return DeleteChild("", true); }

    // Which account owns this folder, and its entries.
    public byte[] Security() { return SecurityOf(handle); }

    // Where a child link leads, with its owner and entries, all read through one handle to the link.
    public TabularrDataLink ReadLink(string name)
    {
        using (SafeFileHandle link = OpenChild(name, ReadControl | Synchronize | ReadAttributes, true)) { return LinkOf(link); }
    }

    // The same for the link -Path.
    public static TabularrDataLink ReadLinkAt(string path)
    {
        using (SafeFileHandle link = CreateFileW(path, ReadControl | Synchronize | ReadAttributes, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero))
        {
            if (link.IsInvalid) { throw new Win32Exception(); }
            return LinkOf(link);
        }
    }

    private static TabularrDataLink LinkOf(SafeFileHandle link)
    {
        // FSCTL_GET_REPARSE_POINT: a tag, then the offset and length of the target's text, which
        // follows at byte 16 for a junction and 20 for a symbolic link.
        byte[] data = new byte[16384];
        int length;
        if (!DeviceIoControl(link, 0x900A8, IntPtr.Zero, 0, data, data.Length, out length, IntPtr.Zero)) { throw new Win32Exception(); }
        uint tag = BitConverter.ToUInt32(data, 0);
        int text = tag == 0xA0000003 ? 16 : 20;
        if (tag != 0xA0000003 && tag != 0xA000000C) { throw new InvalidOperationException("it is no link"); }
        string target = Encoding.Unicode.GetString(data, text + BitConverter.ToUInt16(data, 8), BitConverter.ToUInt16(data, 10));
        TabularrDataLink read = new TabularrDataLink();
        if (target.StartsWith(@"\??\UNC\")) { target = @"\\" + target.Substring(8); }
        else if (target.StartsWith(@"\??\")) { target = target.Substring(4); }
        read.Mounted = target.StartsWith("Volume{");
        read.Target = target;
        read.Security = SecurityOf(link);
        return read;
    }

    private static byte[] SecurityOf(SafeFileHandle opened)
    {
        int needed;
        GetKernelObjectSecurity(opened, 5, null, 0, out needed);
        byte[] descriptor = new byte[needed];
        if (!GetKernelObjectSecurity(opened, 5, descriptor, descriptor.Length, out needed)) { throw new Win32Exception(); }
        return descriptor;
    }

    // Deletes the link -Path itself. Returns '' or why it could not.
    public static string DeleteLink(string path)
    {
        using (SafeFileHandle opened = CreateFileW(path, Delete | Synchronize | ReadAttributes, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero))
        {
            if (opened.IsInvalid) { return new Win32Exception().Message; }
            if ((Attributes(opened) & Link) == 0) { return "it is no link"; }
            return DeleteOpened(opened);
        }
    }

    private SafeFileHandle OpenChild(string name, uint access, bool folder)
    {
        IntPtr text = Marshal.StringToHGlobalUni(name);
        IntPtr unicode = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(UnicodeString)));
        try
        {
            UnicodeString value = new UnicodeString();
            value.Length = (ushort) (name.Length * 2);
            value.MaximumLength = (ushort) (name.Length * 2 + 2);
            value.Buffer = text;
            Marshal.StructureToPtr(value, unicode, false);
            ObjectAttributes attributes = new ObjectAttributes();
            attributes.Length = Marshal.SizeOf(typeof(ObjectAttributes));
            attributes.Root = handle.DangerousGetHandle();
            attributes.Name = unicode;
            attributes.Attributes = 0x40;
            SafeFileHandle opened;
            IoStatus status;
            // The link itself, for backup, synchronous, and a folder or a file as asked.
            uint options = 0x204020 | (folder ? 1u : 0x40u);
            int result = NtOpenFile(out opened, access, ref attributes, out status, 7, options);
            if (result != 0) { throw new Win32Exception(RtlNtStatusToDosError(result)); }
            return opened;
        }
        finally
        {
            Marshal.FreeHGlobal(unicode);
            Marshal.FreeHGlobal(text);
        }
    }

    private static uint Attributes(SafeFileHandle opened)
    {
        IntPtr buffer = Marshal.AllocHGlobal(8);
        try
        {
            if (!GetFileInformationByHandleEx(opened, 9, buffer, 8)) { throw new Win32Exception(); }
            return (uint) Marshal.ReadInt32(buffer);
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }

    private static string DeleteOpened(SafeFileHandle opened)
    {
        IntPtr buffer = Marshal.AllocHGlobal(40);
        try
        {
            // FileDispositionInfoEx: delete at once, a read-only file too.
            Marshal.WriteInt32(buffer, 0x13);
            if (SetFileInformationByHandle(opened, 21, buffer, 4)) { return ""; }
            int error = Marshal.GetLastWin32Error();
            // A file system or a Windows without it takes FileDispositionInfo, which refuses a
            // read-only file.
            if (error == 1 || error == 50 || error == 87)
            {
                Marshal.WriteInt32(buffer, 1);
                if (SetFileInformationByHandle(opened, 4, buffer, 4)) { return ""; }
                error = Marshal.GetLastWin32Error();
            }
            return new Win32Exception(error).Message;
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }
}
'@

# What Tabularr stores, by kind of folder. Files is the pattern a file's name matches whole, Dirs
# the folders a kind holds, each a pattern or a name, and Own the folders whose name alone makes
# them Tabularr's, which are the ones followed when they are links. A folder in neither list stays
# with all it holds. 'tree' holds whatever Tabularr unpacked there, and Alone marks the kinds whose
# files have names of Tabularr's alone.
# BEGIN the data root names, written by php tools/data-root-names.php from AppDataRoot::NAMES.
$TabularrDataKinds = @{
    'root' = @{ Files = '(config\.json(\.lock|\.\d+\.tmp)?|config\.restored\-from\-backup\.json|config\.before\-one\-store\.json|libraries\-and\-connections\.json(\.lock|\.\d+\.tmp)?|claim\-code\.txt)'; Own = @{ 'databases' = 'database'; 'logs' = 'log'; 'backups' = 'backup'; 'library-lists' = 'lists'; 'exports' = 'exports'; 'watch-history' = 'watched'; 'cache' = 'cache'; 'temp' = 'temp'; 'transcode' = 'transcode'; 'runtime' = 'runtime'; 'support' = 'support'; 'tools' = 'tools'; 'tasks' = 'empty'; 'scripts' = 'empty'; '.config' = 'homeconfig'; '.local' = 'homelocal' } }
    'empty' = @{}
    'tree' = @{ Files = '(.+)'; Dirs = @(, @('.+', 'tree')) }
    'database' = @{ Files = '((tabularr\.db|runtime\.db))(\-(wal|shm|journal)|\.lock|\.swap\.lock|\.swap\-journal(\.tmp)?|\.restored\.lock|\.staging\.lock|\.restored\-(config|serving|report)(\.[A-Za-z0-9._-]+)?|\.pending\-restore(\-(config|serving|report))?(\.[A-Za-z0-9._-]+)?(\-(wal|shm|journal))?|\.(swap|restore)\-[0-9a-f]{12}(\.tmp)?(\-(wal|shm|journal))?|\.set\-aside\-\d{8}\-\d{6}(\-\d+)?(\-(wal|shm))?)?'; Own = @{ '.backup-working' = 'backupwork' }; Alone = $true; Needs = 'tabularr.db' }
    'log' = @{ Log = $true; Alone = $true }
    'backup' = @{ Files = '((backup|pre_restore)_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_\d{8}_\d{6}(_\d+)?\.db|pre_update_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_from_v\d+_\d{8}_\d{6}(_\d+)?\.db|pre_update_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_from_v\d+_\d{8}_\d{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(\-(wal|shm|journal))?)?'; Alone = $true }
    'backupwork' = @{ Files = '((backup|pre_restore)_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_\d{8}_\d{6}(_\d+)?\.db|pre_update_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_from_v\d+_\d{8}_\d{6}(_\d+)?\.db|pre_update_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_from_v\d+_\d{8}_\d{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(\-(wal|shm|journal))?)?'; Dirs = @(, @('[0-9a-f]{12}', 'backuprun')); Alone = $true }
    'backuprun' = @{ Files = '((backup|pre_restore)_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_\d{8}_\d{6}(_\d+)?\.db|pre_update_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_from_v\d+_\d{8}_\d{6}(_\d+)?\.db|pre_update_v\d+\.\d+\.\d+[A-Za-z0-9.-]*_from_v\d+_\d{8}_\d{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(\-(wal|shm|journal))?)?' }
    'lists' = @{ Files = '(\.library\-list\-partial\-[0-9a-f]{8}\.lock)'; Dirs = @(, @('(library\-list\-\d{8}\-\d{6}(\-\d+)?|\.library\-list\-partial\-[0-9a-f]{8})', 'list')); Alone = $true }
    'list' = @{ Files = '((radarr|sonarr|lidarr)\-list\.json|export\.json|tabularr\-titles\-[0-9-]+\.csv|tabularr\-files\-[0-9-]+\.csv(\.gz)?)' }
    'watched' = @{ Files = '(written\-[0-9a-f]{16}\-[0-9a-f]{16}\.jsonl|last\-save\-name\.txt)'; Dirs = @(, @('watch\-history\-\d{8}\-\d{6}(\-\d{1,3})?', 'watchsave')); Alone = $true }
    'watchsave' = @{ Files = '(manifest\.json|marks\.jsonl\.gz|preview\.json)' }
    'exports' = @{ Files = '(media\-table\-\d+\.csv(\.[A-Za-z0-9._-]+\.tmp)?)'; Alone = $true }
    'cache' = @{ Files = '(online\-presets\.json)'; Own = @{ 'artwork' = 'images'; 'icons' = 'images' } }
    'images' = @{ Files = '([A-Za-z0-9._-]+\.(cache|miss|tmp|probe|probing|up|marker))' }
    'temp' = @{ Dirs = @(@('scratch\-(\d+|[0-9a-f]{12})', 'tree'), @('scan\-enrich\-lanes\-\d+\.[0-9a-f.]+', 'tree')) }
    'transcode' = @{ Own = @{ 'hls' = 'hls' } }
    'hls' = @{ Dirs = @(, @('[A-Za-z0-9._-]+', 'stream')) }
    'stream' = @{ Files = '(playlist\.m3u8(\.tmp)?|\.ffmpeg_out\.m3u8(\.tmp)?|\.served\.m3u8|\.hls\.(lock|canceled|alive)|\.hls\.limit|\.segment_layout|\.restart_anchor|\.duration|\.source(_path|_stamp)?|seg_\d+\.ts(\.tmp)?)' }
    'support' = @{ Files = '(support\-(export|logs)_[A-Za-z0-9._-]+\.(db|log)(\.gz)?(\.[0-9a-f]{8}\.tmp)?(\-(wal|shm|journal))?)'; Alone = $true }
    'tools' = @{ Own = @{ '.staging' = 'staging'; '.downloads' = 'downloads'; 'tessdata' = 'models' }; Dirs = @(, @('[a-z][a-z0-9_]*', 'tool')) }
    'downloads' = @{ Files = '(\.lock|[a-z][a-z0-9_]*\-[0-9a-f]{64}\.[a-z0-9.]+)' }
    'staging' = @{ Dirs = @(, @('[a-z][a-z0-9_]*\-.+', 'tree')) }
    'tool' = @{ Files = '(.+)'; Dirs = @(, @('.+', 'tree')); Record = '.installed.json' }
    'models' = @{ Files = '([A-Za-z0-9_]+\.traineddata)' }
    'runtime' = @{ Files = '(shutdown\-intent|refused\-start|supervisor\.lock|provision\-preflight\.(out|err)|port\-check\.\d+\.out|admin\-port\.json|admin\.sock|Caddyfile|power\-intent|stop\-requested|boot\-banner\.pid|boot\-error\.log|database\-damage\.json|database\-epoch|database\-opened|database\-recovery\.lock|database\-compaction\.lock|database\-compaction\.json|in\-place\-edit\.lock|database\-recovery\-form|database\-recovery\-code|database\-recovery\-attempts|database\-recovery\-account|new\-database\-consent|directory\-sizes\.json|known\-browser\.key|login\-form\.key|api\-token\-fingerprint\.key|address\-check\.key|download\-ticket\.key|preset\-source\-key|plex\-provider\.json|plex\-provider\-activity\.json|plex\-provider\-hosts\.json|this\-machine\-names\.json|migrate\.log|migration\.lock|migration\-state\.json|migration\-runner\.started|worker\-bootstrap\.log|embedded\-text\-extract\.log|notification\-worker\.log|notifications\.lock|script\-task\-probe\.log|script\-task\-probe\.lock|script\-task\-probe\.request|setup\-webhook\-job\.log|waveform\-read\.log|setup\-webhooks\-[a-z]+\.json|process\-table\.json|tool\-identity\.json|web\-activity\.stamp|runner\-release\.request|runner\-first\-start\.json|background\-task\-turns\.json|runner\-launch\.json|restore\-report\.json|background\-restore\.json|background\-restore\.log|background\-restore\.lock|background\-restore\.claim|media\-location\-move\.json|library\-draw\.holder|library\-draw\.dropped|changed\-folder\-scan\.lock|webhook\-port\-move\.lock|cli\-viewer\.lock|online\-presets\.lock|port\-changed\.json|webhook\-saves\-unconfirmed\.json|loopback\-relay\.json|plain\-http\-visitor\.json|refused\-host\-names\.json|untrusted\-proxy\.json|startup\-issue\.txt|mercure\-history\.db|earlier\-hub\-history\.txt|backup\-run\.lock|restore\.lock|poster\-fetch\.lock|library\-draw\.lock|library\-edit\.lock|folder\-count\-\d+\.lock|task\-definitions\-[0-9a-f]{12}\.ser|detached\-spawn\-[0-9a-f]{16}\.ps1|spoken\-language\-[0-9a-f]{12}\-\d+(\-speech)?\.wav)((\.[A-Za-z0-9._-]+\.tmp|\.\d+|\.[0-9a-f]{16}\.part)?)?'; Own = @{ 'background' = 'runtimelog'; 'scheduler' = 'runtimelog'; 'watcher' = 'runtimelog'; 'task-worker' = 'runtimelog'; 'live' = 'live'; 'launch-latches' = 'hashes'; 'pacing' = 'hashes'; 'silent-shares' = 'hashes'; 'refused-share-scans' = 'hashes'; 'frankenphp' = 'tree'; 'php' = 'php'; 'sessions' = 'sessions'; 'startup' = 'startup'; 'subtitle-received' = 'received'; 'embedded-text' = 'texts'; 'updates' = 'updates'; 'hls' = 'hls'; 'caddy' = 'caddy'; 'title-sorts' = 'sorts'; 'series-writers' = 'claims'; 'media-server-owed' = 'ledgers'; 'nfo-reads-owed' = 'ledgers'; 'watch-history-owed' = 'ledgers'; 'poster-saves-owed' = 'ledgers'; 'download-tickets-used' = 'ticketmarks'; 'metadata-provider-turns' = 'turns'; 'scan-walks' = 'scanwalks'; 'shared-sets' = 'sharedsets'; 'address-check-receipts' = 'receipts'; 'waveform-locks' = 'waveformlocks'; 'waveform-reads' = 'waveformreads'; 'page-reads' = 'pagereads'; 'held-calls' = 'heldcalls'; 'mkv-edits' = 'mkvheaders' } }
    'runtimelog' = @{ Files = '((background\-runner\.log|(scheduler|library\-watcher|worker\-\d+)\.log)(\.\d+|\.[0-9a-f]{16}\.part)?)' }
    'waveformlocks' = @{ Files = '(\d+\-\d+\.lock)' }
    'scanwalks' = @{ Files = '(\d+\.json)' }
    'sharedsets' = @{ Files = '(folder\-count\-\d+\.lock)' }
    'waveformreads' = @{ Files = '(\.lock|\d+\.json)' }
    'heldcalls' = @{ Files = '(room|\d+\-[0-9a-f]{12}\.(part|\d+\.json))' }
    'pagereads' = @{ Files = '(\d+\-[0-9a-f]{12}\.(path|lock|stop))' }
    'mkvheaders' = @{ Files = '([0-9a-f]{40}\.header)' }
    'live' = @{ Files = '(job\-\d+\.(log(\.1)?|watch|children\.log|active))' }
    'hashes' = @{ Files = '([0-9a-f]{40}(\.(lock|json))?(\.[A-Za-z0-9._-]+\.tmp)?)' }
    'php' = @{ Files = '(php\.ini|trusted\-roots\.pem(\.[0-9a-f]{8}\.tmp)?)' }
    'sorts' = @{ Files = '([0-9a-f]{32}\.(values|ended)|lane\.lock)' }
    'ledgers' = @{ Files = '(\d+\-[0-9a-f]{16}\.ledger)' }
    'claims' = @{ Files = '(\d+\-[0-9a-f]{16}\.claim(\.lock)?|claims\.lock)' }
    'sessions' = @{ Files = '(sess_[A-Za-z0-9,-]+)' }
    'ticketmarks' = @{ Files = '(\d{1,12}\.[0-9a-f]{32})' }
    'receipts' = @{ Files = '(\d{1,12}\.[0-9a-f]{32})' }
    'turns' = @{ Files = '([A-Za-z0-9-]+\.turn)' }
    'startup' = @{ Files = '((startup\-issue\.txt|served)(\.\d+\.tmp)?)' }
    'received' = @{ Dirs = @(, @('[0-9a-f]{32}', 'receivedfiles')) }
    'receivedfiles' = @{ Files = '([0-9a-f]{32}\.json)'; Own = @{ '.tmp' = 'uploads' } }
    'uploads' = @{ Files = '((\.)?upload\-[0-9a-f]{32}\-\d+(\.upload|\.tabularr\-part)(\.complete)?|\.ignore)' }
    'texts' = @{ Files = '(\.queue\-lock|\.worker\-\d+\.lock|\.worker\-\d+\.reserved)'; Dirs = @(, @('\d+\-\d+\-\d+', 'text')) }
    'text' = @{ Files = '(\.lock|[A-Za-z0-9._-]+\.(json|srt|ass|ssa|vtt|sup|sub|idx|txt)(\.styling)?(\.[0-9a-f]+\.tmp)?)' }
    'updates' = @{ Files = '(Tabularr\-[A-Za-z0-9._-]+(\-setup\.exe|\.dmg)(\.part)?|setup\.log|update\-app\.log|update\-app\.run|setup\-outcome\-[A-Za-z0-9._-]+\.txt(\.new)?|root\-update\-request)'; Own = @{ 'tray' = 'tray' } }
    'tray' = @{ Files = '(request\.txt(\.new)?|claim\-[0-9a-f]{32}\.txt|answer\-[0-9a-f]{32}\-\d+\-S\-[0-9-]+\.txt)' }
    'homeconfig' = @{ Own = @{ 'caddy' = 'caddy' } }
    'homelocal' = @{ Own = @{ 'share' = 'homeshare' } }
    'homeshare' = @{ Own = @{ 'caddy' = 'caddy' } }
    'caddy' = @{ Files = '(autosave\.json|instance\.uuid|last_clean\.json|mercure\.db(\.lock)?)'; Own = @{ 'locks' = 'caddylocks' } }
    'caddylocks' = @{ Files = '([A-Za-z0-9._-]+\.lock)' }
}
$TabularrWriteProbe = '\.write\-probe\-[A-Za-z0-9-]+'
$TabularrLogNames = @('app', 'index', 'database_errors', 'command_errors', 'background-runner', 'backup-copy', 'check-downgrade', 'check-port', 'clean-retired-task-files', 'disk-answer', 'embedded-text-extract', 'install-summary', 'install-tool', 'library-scan', 'mediainfo-sync', 'migrate', 'notification-worker', 'provision', 'render-caddyfile', 'restore-backup', 'restore-in-background', 'run', 'scan-enrich', 'script-task-probe', 'setup-webhook-job', 'subfixer', 'task-worker', 'tool-report', 'trash-survey', 'waveform-read', 'scheduler', 'library-watcher')
# END the data root names.

# The first text of a log, unpacked when it is a compressed archive.
function Get-TabularrLogHead($Folder, [string] $Name) {
    $bytes = $Folder.Head($Name, 4096)
    if (-not $Name.EndsWith('.gz')) { return [System.Text.Encoding]::UTF8.GetString($bytes) }
    $unpacked = New-Object byte[] 512
    try {
        $stream = New-Object System.IO.Compression.GZipStream((New-Object System.IO.MemoryStream(, $bytes)), [System.IO.Compression.CompressionMode]::Decompress)
        $read = $stream.Read($unpacked, 0, $unpacked.Length)
        return [System.Text.Encoding]::UTF8.GetString($unpacked, 0, $read)
    } catch {
        return ''
    }
}

# Whether a file in the log folder is one of Tabularr's: the supervisor's and Setup's by their names
# and Setup's words, and any other log, rotated or not, by how its first line starts. An empty log
# is one of Tabularr's by the process it is named for. Outside a folder Setup closed the name must
# be a process's too.
function Test-TabularrOwnLog($Folder, [string] $Name, [bool] $Closed) {
    if ($Name -match '^tabularr\.(\d+\.)?(out|err|wrapper|server\.out|server\.err)(\.\d+)?\.log(\.old|\.\d+)?$') { return $true }
    if ($Name -notmatch '^([A-Za-z0-9_-]+)\.log(\.\d{8}-\d{6}(-\d{1,3})?(\.gz)?)?$') { return $false }
    $process = $Matches[1]
    $head = Get-TabularrLogHead $Folder $Name
    if ($Name -eq 'install.log') { return $head.Contains('post-install.ps1') -or $head.Contains('[install-service]') -or $head.Contains('[grant-library-folders]') }
    $named = $TabularrLogNames -contains $process -or $process -match '^system-[a-z0-9-]+$'
    if ($head -eq '' -and $named) { return $Folder.Head($Name, 1).Length -eq 0 }
    return ($Closed -or $named) -and $head -match '^\[[A-Z]+\] \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3} [+-]\d{2}:\d{2}(:| \[)'
}

function Test-TabularrOwnFile($Folder, [string] $Kind, [string] $Name, [bool] $Closed) {
    if ($Name -match "^($TabularrWriteProbe)`$") { return $true }
    $rule = $TabularrDataKinds[$Kind]
    if ($rule.Log) { return Test-TabularrOwnLog $Folder $Name $Closed }
    return [bool] ($rule.Files -and $Name -match "^($($rule.Files))`$")
}

# The kind of a folder in a folder of this kind, or '' when it is not Tabularr's.
function Get-TabularrOwnKind([string] $Kind, [string] $Name) {
    $rule = $TabularrDataKinds[$Kind]
    if ($rule.Own -and $rule.Own.ContainsKey($Name)) { return $rule.Own[$Name] }
    foreach ($entry in @($rule.Dirs)) {
        if ($entry -and $Name -match "^($($entry[0]))`$") { return $entry[1] }
    }
    return ''
}

# What one run left, as objects with the Folder, the Path, and why, the folders it has been in, and
# whether the one it is in is the data root itself or a folder Setup closed.
function New-TabularrDataRun() {
    return @{ Left = New-Object 'System.Collections.Generic.List[object]'; Seen = @(); ClosedFolders = @(); Closed = $true; Deleted = 0 }
}

function Add-TabularrLeft($Run, [string] $Path, [string] $Why = '') {
    $Run.Left.Add([pscustomobject]@{ Folder = Split-Path -Parent $Path; Path = $Path; Why = $Why })
}

# Deletes what Tabularr stored in an opened folder, and adds the rest to the run.
function Remove-TabularrDataContents($Run, $Folder, [string] $Kind, [string] $Path) {
    $rule = $TabularrDataKinds[$Kind]
    $entries = @($Folder.List())
    $needs = @($(if ($rule.Record) { $rule.Record }), $(if (-not $Run.Closed -and $rule.Needs) { $rule.Needs }) | Where-Object { $_ })
    foreach ($needed in $needs) {
        if (@($entries | Where-Object { $_.Name -eq $needed -and -not $_.IsFolder }).Count -eq 0) {
            Add-TabularrLeft $Run $Path
            return
        }
        # What shows whose folder it is goes last, so a deletion cut short is finished by the next one.
        $entries = @($entries | Where-Object { $_.Name -ne $needed }) + @($entries | Where-Object { $_.Name -eq $needed })
    }
    foreach ($entry in $entries) {
        $child = Join-Path $Path $entry.Name
        if ($entry.IsLink) {
            if ($entry.IsFolder -and $rule.Own -and $rule.Own.ContainsKey($entry.Name)) {
                Remove-TabularrLinkedData $Run $Folder $entry.Name $child $rule.Own[$entry.Name]
            } else {
                Add-TabularrLeft $Run $child 'a link, which was not followed'
            }
        } elseif ($entry.IsFolder) {
            $kindOfChild = Get-TabularrOwnKind $Kind $entry.Name
            if ($kindOfChild -eq '') {
                Add-TabularrLeft $Run $child
                continue
            }
            Remove-TabularrDataFolder $Run $Folder $entry.Name $kindOfChild $child
        } elseif (Test-TabularrOwnFile $Folder $Kind $entry.Name $Run.Closed) {
            $failure = $Folder.DeleteChild($entry.Name, $false)
            if ($failure -ne '') { Add-TabularrLeft $Run $child $failure } else { $Run.Deleted++ }
        } else {
            Add-TabularrLeft $Run $child
        }
    }
}

# Why a .NET call failed, without PowerShell's words around it.
function Get-TabularrFailure($ErrorRecord) {
    return $ErrorRecord.Exception.GetBaseException().Message
}

# Deletes what Tabularr stored in one folder of an opened one, and the folder once it is empty.
function Remove-TabularrDataFolder($Run, $Parent, [string] $Name, [string] $Kind, [string] $Path) {
    try {
        $opened = $Parent.OpenFolder($Name)
    } catch {
        Add-TabularrLeft $Run $Path (Get-TabularrFailure $_)
        return
    }
    try {
        $before = $Run.Left.Count
        $deleted = $Run.Deleted
        Remove-TabularrDataContents $Run $opened $Kind $Path
        # An empty folder elsewhere may be anybody's, whatever its name.
        if (-not $Run.Closed -and $Run.Deleted -eq $deleted) {
            if ($Run.Left.Count -eq $before) { Add-TabularrLeft $Run $Path }
            return
        }
        $failure = $opened.DeleteSelf()
        if ($failure -ne '' -and $Run.Left.Count -eq $before) { Add-TabularrLeft $Run $Path $failure }
    } finally {
        $opened.Dispose()
    }
}

# Whether nobody but administrators, Windows, and the app could change what a link leads to, by the
# owner and entries read with it. Modify on the data root makes an account the app's.
function Test-TabularrOnlyTrustedChange([byte[]] $Security, [string[]] $AppSids) {
    $descriptor = New-Object System.Security.AccessControl.RawSecurityDescriptor ($Security, 0)
    $trusted = @(Get-TabularrTrustedFolderSids) + @($TabularrDataRootServiceSid) + @($AppSids)
    if ($trusted -notcontains $descriptor.Owner.Value -or $null -eq $descriptor.DiscretionaryAcl) { return $false }
    foreach ($ace in $descriptor.DiscretionaryAcl) {
        if ($ace.AceQualifier -ne [System.Security.AccessControl.AceQualifier]::AccessAllowed) { continue }
        # 8 is InheritOnly, and -band refuses the enum itself, which holds bytes.
        if ([int] $ace.AceFlags -band 8) { continue }
        # Write data, write attributes, delete, change permissions, take ownership, generic write and all.
        if (([int] $ace.AccessMask -band 0x500D0102) -ne 0 -and $trusted -notcontains $ace.SecurityIdentifier.Value) { return $false }
    }
    return $true
}

# The accounts other than Windows' own that hold Modify or more on a folder, which are the app's on
# a data root Setup closed.
function Get-TabularrAppSids([byte[]] $Security) {
    $descriptor = New-Object System.Security.AccessControl.RawSecurityDescriptor ($Security, 0)
    return @($descriptor.DiscretionaryAcl | Where-Object {
            $_.AceQualifier -eq [System.Security.AccessControl.AceQualifier]::AccessAllowed -and
            ([int] $_.AccessMask -band 0x1301BF) -eq 0x1301BF -and $_.SecurityIdentifier.Value -match '^S-1-5-(21|80)-'
        } | ForEach-Object { $_.SecurityIdentifier.Value })
}

# Opens the folder a link leads to, or says why it is not followed. Returns Folder, Landing, Closed,
# which says that Setup closed it, and Why.
function Open-TabularrLanding($Run, $Link, [string] $Path, [string] $Kind) {
    $result = @{ Folder = $null; Landing = ''; Closed = $false; Why = '' }
    if ($Link.Mounted) {
        $result.Why = 'a drive mounted there, which was not followed'
        return $result
    }
    if (@(Get-TabularrTrustedOwnerSids) -notcontains (New-Object System.Security.AccessControl.RawSecurityDescriptor ($Link.Security, 0)).Owner.Value) {
        $result.Why = 'a standard account made this link, so it was not followed'
        return $result
    }
    $named = $Link.Target
    if (-not [System.IO.Path]::IsPathRooted($named)) { $named = Join-Path (Split-Path -Parent $Path) $named }
    $target = Get-TabularrLinkTarget $named "The folder $Path"
    $result.Landing = $target.Landing
    if ($target.Untrusted) {
        $result.Why = 'it leads through a link a standard account made, so it was not followed'
    } elseif ($target.Landing -eq '') {
        $result.Why = 'a link to a folder that is not there'
    } elseif ($target.Refusal -ne '') {
        $result.Why = "it leads to $($target.Landing), which holds more than Tabularr's data, so it was not followed"
    } elseif ($Run.Seen -contains $target.Landing.TrimEnd('\')) {
        $result.Why = 'a link to a folder that another link leads to'
    }
    if ($result.Why -ne '') { return $result }

    try {
        $opened = [TabularrDataFolder]::Open($target.Landing, $target.Landing)
    } catch {
        $result.Why = "a link to $($target.Landing), which was not followed: $(Get-TabularrFailure $_)"
        return $result
    }
    $result.Closed = (Test-TabularrClosedBySetup $opened.Security()) -or
        @($Run.ClosedFolders | Where-Object { Test-TabularrWithin $target.Landing $_ }).Count -gt 0
    $alone = [bool] $TabularrDataKinds[$Kind].Alone -and $target.Chain.Count -eq 0 -and (Test-TabularrOnlyTrustedChange $Link.Security $Run.AppSids)
    if (-not $result.Closed -and -not $alone) {
        $opened.Dispose()
        $result.Why = "a link to $($target.Landing), which Setup did not close, so it was not followed"
        return $result
    }
    $result.Folder = $opened
    return $result
}

# Deletes what Tabularr stored in the folder a link in an opened folder leads to, then that folder
# once it is empty, then the link. A link whose folder holds something else stays.
function Remove-TabularrLinkedData($Run, $Parent, [string] $Name, [string] $Path, [string] $Kind) {
    $link = $null
    if ($Kind -eq 'empty') {
        Add-TabularrLeft $Run $Path 'a link, which was not followed'
        return
    }
    try {
        $link = if ($null -ne $Parent) { $Parent.ReadLink($Name) } else { [TabularrDataFolder]::ReadLinkAt($Path) }
    } catch {
        Add-TabularrLeft $Run $Path "a link, which was not followed: $(Get-TabularrFailure $_)"
        return
    }
    $landed = Open-TabularrLanding $Run $link $Path $Kind
    if ($null -eq $landed.Folder) {
        Add-TabularrLeft $Run $Path $landed.Why
        return
    }
    $before = $Run.Left.Count
    $closed = $Run.Closed
    $Run.Closed = $landed.Closed
    Remove-TabularrLandedData $Run $landed.Folder $landed.Landing $Kind
    $Run.Closed = $closed
    if ($Run.Left.Count -gt $before -or (Test-TabularrStillThere $landed.Landing)) {
        Add-TabularrLeft $Run $Path "a link to $($landed.Landing)"
        return
    }
    $failure = if ($null -ne $Parent) { $Parent.DeleteChild($Name, $true) } else { [TabularrDataFolder]::DeleteLink($Path) }
    if ($failure -ne '') { Add-TabularrLeft $Run $Path $failure }
}

# Deletes what Tabularr stored in an opened folder that a link or the data root is, and the folder
# once it is empty.
function Remove-TabularrLandedData($Run, $Folder, [string] $Landing, [string] $Kind) {
    $Run.Seen += $Landing.TrimEnd('\')
    if ($Run.Closed) { $Run.ClosedFolders += $Landing.TrimEnd('\') }
    if ($Kind -eq 'root') { $Run.AppSids = @(Get-TabularrAppSids $Folder.Security()) }
    try {
        $before = $Run.Left.Count
        $deleted = $Run.Deleted
        Remove-TabularrDataContents $Run $Folder $Kind $Landing
        if (-not $Run.Closed -and $Run.Deleted -eq $deleted) {
            if ($Run.Left.Count -eq $before) { Add-TabularrLeft $Run $Landing }
            return
        }
        $failure = $Folder.DeleteSelf()
        if ($failure -ne '' -and $Run.Left.Count -eq $before) { Add-TabularrLeft $Run $Landing $failure }
    } finally {
        $Folder.Dispose()
    }
}

# The folders config.json has the app store its data in outside the data root. They are the user's
# own choice and are named rather than deleted.
function Get-TabularrFoldersElsewhere([string] $Root, [string[]] $Inside) {
    $folders = @()
    try {
        $config = Read-SharedText (Join-Path $Root 'config.json') | ConvertFrom-Json
    } catch {
        return $folders
    }
    foreach ($key in @('db_dir', 'log_dir', 'db_backup_dir', 'library_list_dir', 'temp_dir', 'transcode_dir', 'trash_dir')) {
        $value = ''
        if ($null -ne $config.global_config) { $value = ([string] $config.global_config.$key).Trim().Replace('/', '\').TrimEnd('\') }
        if ($value -notmatch '^([A-Za-z]:\\|\\\\)') { continue }
        if (@($Inside | Where-Object { Test-TabularrWithin $value $_ }).Count -gt 0 -or $folders -contains $value) { continue }
        # A share is named without asking it, because one that does not answer takes a minute.
        if (-not $value.StartsWith('\\') -and -not (Test-Path -LiteralPath $value)) { continue }
        $folders += $value
    }
    return $folders
}

# Deletes what Tabularr stored in the data root, and returns the run.
function Remove-TabularrData([string] $DataDir) {
    $run = New-TabularrDataRun
    if (-not ('TabularrDataFolder' -as [type])) { Add-Type -TypeDefinition $TabularrDataFolderSource }
    $item = Get-Item -LiteralPath $DataDir -Force -ErrorAction SilentlyContinue
    if ($null -eq $item) { return $run }

    $landing = Get-TabularrLinkLanding $DataDir
    $elsewhere = @()
    if ($landing -ne '') { $elsewhere = @(Get-TabularrFoldersElsewhere $landing @($DataDir, $landing)) }
    if (Test-TabularrLinkItem $item) {
        Remove-TabularrLinkedData $run $null '' $DataDir 'root'
    } else {
        $target = Get-TabularrLinkTarget $DataDir "The data folder $DataDir"
        if ($target.Refusal -ne '') {
            Add-TabularrLeft $run $DataDir 'it does not lead to a folder of its own, so nothing in it was deleted'
            return $run
        }
        try {
            $opened = [TabularrDataFolder]::Open($target.Landing, $target.Landing)
            Remove-TabularrLandedData $run $opened $target.Landing 'root'
        } catch {
            Add-TabularrLeft $run $DataDir (Get-TabularrFailure $_)
        }
    }
    foreach ($folder in $elsewhere) {
        if ($folder.StartsWith('\\') -or (Test-Path -LiteralPath $folder)) {
            Add-TabularrLeft $run $folder 'the settings have Tabularr use this folder outside its data folder'
        }
    }
    return $run
}

# Whether a path still exists, a link that leads nowhere included.
function Test-TabularrStillThere([string] $Path) {
    try {
        $null = [System.IO.File]::GetAttributes($Path)
        return $true
    } catch [System.IO.FileNotFoundException], [System.IO.DirectoryNotFoundException] {
        return $false
    } catch {
        return $true
    }
}

# The lines for the person. More than five things left in one folder are named by the folder.
function Get-TabularrLeftLines($Run) {
    $lines = @()
    # What a link back into the data root led to may be gone by now.
    $left = @($Run.Left | Where-Object { $_.Why -ne '' -or (Test-TabularrStillThere $_.Path) })
    foreach ($group in @($left | Group-Object -Property Folder)) {
        $plain = @($group.Group | Where-Object { $_.Why -eq '' })
        foreach ($entry in @($group.Group | Where-Object { $_.Why -ne '' })) { $lines += "$($entry.Path) ($($entry.Why))" }
        if ($plain.Count -gt 5) {
            $lines += "$($group.Name) ($($plain.Count) files and folders Tabularr did not make)"
        } else {
            foreach ($entry in $plain) { $lines += $entry.Path }
        }
    }
    return $lines
}

if ($DataDir -ne '') {
    $lines = @()
    $code = 1
    try {
        $lines = @(Get-TabularrLeftLines (Remove-TabularrData $DataDir))
        $code = if ($lines.Count -eq 0) { 0 } else { 3 }
    } catch {
        $lines = @("$DataDir (Windows would not let it be deleted: $(Get-TabularrFailure $_))")
    }
    if ($Report -ne '') {
        # With nothing left there is no report, because an empty one reads as one empty line.
        Remove-Item -LiteralPath $Report -Force -ErrorAction SilentlyContinue
        if ($lines.Count -gt 0) { Set-Content -LiteralPath $Report -Value $lines -Encoding UTF8 }
    } else {
        $lines
    }
    exit $code
}
