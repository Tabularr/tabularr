// Which library paths the Windows service cannot open, as a function of what it is told.
//
// tabularr.iss asks the machine and passes the answers in. service-reach-check.iss runs a
// table of cases through this same copy, so the rule is proved without installing anything,
// and Tests\Unit\Deployment\ServiceLibraryReachTest holds that table's required rows.
//
// A drive letter belongs to the logon session that created it, and the service runs in a
// session of its own. The service sees only the letters in the global namespace, which are
// local disks and mounts made by SYSTEM. A mapped network drive and a RaiDrive, rclone or
// Google Drive letter are absent there. docs/NETWORK_STORAGE.md "The rule: a service has no
// drive letters" carries the measurements.

// QueryDosDeviceW answers for `Global\X:` from the global namespace alone, whatever session
// asks, so an elevated Setup gets the service's view. Measured on 2026-11-08: local disks
// resolve there, and an SMB mapping and two RaiDrive letters return ERROR_FILE_NOT_FOUND.
// The target buffer is a String Setup sizes, because Pascal Script has no PWideChar.
function QueryDosDeviceW(lpDeviceName: String; lpTargetPath: String; ucchMax: Cardinal): Cardinal;
  external 'QueryDosDeviceW@kernel32.dll stdcall';

// The letters the service sees, in upper case, such as 'CDE'.
function GlobalDriveLetters(): String;
var
  I: Integer;
  Letter: String;
  Target: String;
begin
  Result := '';
  for I := 0 to 25 do
  begin
    Letter := Chr(Ord('A') + I);
    Target := StringOfChar(' ', 1024);
    if QueryDosDeviceW('Global\' + Letter + ':', Target, 1024) <> 0 then
      Result := Result + Letter;
  end;
end;

// The drive letter a path starts with, in upper case, or '' when it starts with none.
//
// Both separators are accepted, because config.json stores `X:/Movies` and a person types
// `X:\Movies`. A colon later in a path names no drive.
function PathDriveLetter(const Path: String): String;
var
  Letter: String;
begin
  Result := '';
  if Length(Path) < 2 then
    Exit;
  if Copy(Path, 2, 1) <> ':' then
    Exit;
  if (Length(Path) > 2) and (Copy(Path, 3, 1) <> '\') and (Copy(Path, 3, 1) <> '/') then
    Exit;

  Letter := Uppercase(Copy(Path, 1, 1));
  if (Letter >= 'A') and (Letter <= 'Z') then
    Result := Letter;
end;

// Whether the service cannot open this path, given the letters every session sees.
//
// A UNC path is not judged here. It names the share rather than one session's alias for it,
// and whether the service's account may open that share is a question only the share answers.
function PathOutOfServiceReach(const Path, GlobalDrives: String): Boolean;
var
  Letter: String;
begin
  Letter := PathDriveLetter(Path);
  Result := (Letter <> '') and (Pos(Letter, Uppercase(GlobalDrives)) = 0);
end;

// The path with the separators File Explorer shows.
function WindowsSpelling(const Path: String): String;
begin
  Result := Path;
  StringChangeEx(Result, '/', '\', True);
end;

// The same folder by the share a drive letter maps to, or '' when the mapping is unknown.
function ShareSpelling(const Path, RemotePath: String): String;
var
  Share: String;
  Rest: String;
begin
  Result := '';
  Share := WindowsSpelling(Trim(RemotePath));
  if Share = '' then
    Exit;

  while (Length(Share) > 2) and (Copy(Share, Length(Share), 1) = '\') do
    Share := Copy(Share, 1, Length(Share) - 1);

  Rest := WindowsSpelling(Copy(Path, 3, Length(Path) - 2));
  while Copy(Rest, Length(Rest), 1) = '\' do
    Rest := Copy(Rest, 1, Length(Rest) - 1);

  Result := Share + Rest;
end;

// One line of the warning, naming the library and its path, and the share behind the letter
// when that is known. It is '' for a path the service can open.
function ServiceReachLine(const Name, Path, RemotePath, GlobalDrives: String): String;
var
  Share: String;
begin
  Result := '';
  if not PathOutOfServiceReach(Path, GlobalDrives) then
    Exit;

  Result := Name + ': ' + WindowsSpelling(Path);
  Share := ShareSpelling(Path, RemotePath);
  if Share <> '' then
    Result := Result + ', which is ' + Share;
end;
