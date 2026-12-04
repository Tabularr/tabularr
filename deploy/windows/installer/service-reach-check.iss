; Runs the service-reach cases through the REAL Pascal rule in service-reach.iss.
;
; This is not an installer. It compiles a throwaway executable whose InitializeSetup runs the
; table and then returns False, so nothing is ever installed. Compile it and run the result:
;
;   & "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe" deploy\windows\installer\service-reach-check.iss
;   & .\deploy\windows\installer\dist-check\service-reach-check.exe /VERYSILENT /SUPPRESSMSGBOXES /OUT=result.txt
;   Get-Content result.txt
;
; The verdict goes to /OUT=, default %TEMP%\service-reach-check.txt, and to a message box only
; when no /OUT= is given. A green run writes "PASS (n rows)" and a red one names every row
; that disagreed. The exit code carries no verdict, because Setup exits 1 whenever
; InitializeSetup returns False.
;
; Tests\Unit\Deployment\ServiceLibraryReachTest parses the Check() and CheckLine() lines and
; requires the rows that pin the rule, so keep them one per line in the shapes
; `Check('path', 'global letters', expected);` and
; `CheckLine('name', 'path', 'remote path', 'global letters', 'expected line');`.

#define OutputDir "dist-check"

[Setup]
AppName=Service reach check
AppVersion=1.0
DefaultDirName={tmp}\service-reach-check
OutputDir={#OutputDir}
OutputBaseFilename=service-reach-check
; Nothing is installed and nothing needs elevating, because this exe prints a result.
PrivilegesRequired=lowest
Uninstallable=no
CreateAppDir=no
DisableStartupPrompt=yes

[Code]
#include "service-reach.iss"

var
  Failures: String;
  Rows: Integer;

function Flag(Value: Boolean): String;
begin
  if Value then
    Result := 'yes'
  else
    Result := 'no';
end;

procedure Check(const Path, GlobalDrives: String; Expected: Boolean);
var
  Actual: Boolean;
begin
  Rows := Rows + 1;
  Actual := PathOutOfServiceReach(Path, GlobalDrives);
  if Actual <> Expected then
    Failures := Failures + Format('  path=%s global=%s gave %s, expected %s', [Path, GlobalDrives, Flag(Actual), Flag(Expected)]) + #13#10;
end;

procedure CheckLine(const Name, Path, RemotePath, GlobalDrives, Expected: String);
var
  Actual: String;
begin
  Rows := Rows + 1;
  Actual := ServiceReachLine(Name, Path, RemotePath, GlobalDrives);
  if Actual <> Expected then
    Failures := Failures + Format('  name=%s path=%s remote=%s global=%s gave "%s", expected "%s"', [Name, Path, RemotePath, GlobalDrives, Actual, Expected]) + #13#10;
end;

// The one row that asks this machine. The system drive is a local disk, so it is in the
// global namespace on every Windows install, and a QueryDosDeviceW declaration that marshals
// its arguments wrongly answers with no letters at all.
procedure CheckSystemDriveIsGlobal();
var
  Letters: String;
  SystemDrive: String;
begin
  Rows := Rows + 1;
  Letters := GlobalDriveLetters();
  SystemDrive := PathDriveLetter(ExpandConstant('{sd}'));
  if (SystemDrive = '') or (Pos(SystemDrive, Letters) = 0) then
    Failures := Failures + Format('  GlobalDriveLetters gave "%s", which lacks the system drive %s', [Letters, ExpandConstant('{sd}')]) + #13#10;
end;

function InitializeSetup(): Boolean;
var
  Verdict: String;
  OutPath: String;
begin
  Failures := '';
  Rows := 0;

  Check('X:/Movies', 'C', True);
  Check('X:\Movies', 'C', True);
  Check('x:/Movies', 'CX', False);
  Check('C:/Media/Movies', 'C', False);
  Check('X:', 'C', True);
  Check('X:/', 'C', True);
  Check('//nas/media/Movies', 'C', False);
  Check('\\nas\media\Movies', 'C', False);
  Check('/media/Movies', 'C', False);
  Check('Movies/X:/Films', 'C', False);
  Check('XY:/Movies', 'C', False);
  Check('X:Movies', 'C', False);
  Check('1:/Movies', '', False);
  Check('', 'C', False);
  Check('D:/Movies', '', True);

  CheckLine('Movies', 'X:/Movies', '', 'C', 'Movies: X:\Movies');
  CheckLine('Movies', 'X:/Movies', '\\nas\media', 'C', 'Movies: X:\Movies, which is \\nas\media\Movies');
  CheckLine('Movies', 'X:/Movies/', '\\nas\media\', 'C', 'Movies: X:\Movies\, which is \\nas\media\Movies');
  CheckLine('Everything', 'X:/', '\\nas\media', 'C', 'Everything: X:\, which is \\nas\media');
  CheckLine('Movies', 'C:/Media/Movies', '', 'C', '');
  CheckLine('Movies', '//nas/media/Movies', '', 'C', '');

  CheckSystemDriveIsGlobal();

  if Failures = '' then
    Verdict := Format('PASS (%d rows)', [Rows])
  else
    Verdict := Format('FAIL (%d rows)', [Rows]) + #13#10 + Failures;

  OutPath := ExpandConstant('{param:OUT|' + ExpandConstant('{%TEMP}') + '\service-reach-check.txt}');
  SaveStringToFile(OutPath, Verdict + #13#10, False);

  // The box is for someone who double-clicked the exe, and a run given /OUT= is a script.
  if ExpandConstant('{param:OUT|}') = '' then
  begin
    if Failures = '' then
      MsgBox(Verdict, mbInformation, MB_OK)
    else
      MsgBox(Verdict, mbError, MB_OK);
  end;

  // Always False, because this is a test harness rather than an installer.
  Result := False;
end;
