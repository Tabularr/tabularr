; Runs the program folder cases through the REAL Pascal rule in program-folder.iss.
;
; This is not an installer. It compiles a throwaway executable whose InitializeSetup runs the
; table and then returns False, so nothing is ever installed. Compile it and run the result:
;
;   & "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe" deploy\windows\installer\program-folder-check.iss
;   & .\deploy\windows\installer\dist-check\program-folder-check.exe /VERYSILENT /SUPPRESSMSGBOXES /OUT=result.txt
;   Get-Content result.txt
;
; The verdict goes to /OUT=, default %TEMP%\program-folder-check.txt, and to a message box only
; when no /OUT= is given. A green run writes "PASS (n rows)" and a red one names every row that
; disagreed. The exit code carries no verdict, because Setup exits 1 whenever InitializeSetup
; returns False.
;
; Tests\Unit\Deployment\ProgramFolderNameTest parses the Check() lines and requires the rows that
; pin the rule, so keep them one per line in the shape `Check('folder', refused);`. A letter outside
; English is written as its character code, such as #$00E9 for an accented e, because the
; compiler reads a script without a byte order mark in the ANSI code page.

#define OutputDir "dist-check"

[Setup]
AppName=Program folder check
AppVersion=1.0
DefaultDirName={tmp}\program-folder-check
OutputDir={#OutputDir}
OutputBaseFilename=program-folder-check
; Nothing is installed and nothing needs elevating, because this exe prints a result.
PrivilegesRequired=lowest
Uninstallable=no
CreateAppDir=no
DisableStartupPrompt=yes

[Code]
#include "program-folder.iss"

var
  Failures: String;
  Rows: Integer;

procedure Check(const Dir: String; Refused: Boolean);
begin
  Rows := Rows + 1;
  if (ProgramFolderRefusal(Dir) <> '') <> Refused then
    Failures := Failures + '  ' + Dir + #13#10;
end;

// Which sentence the step before anything is written says over an install in PreviousDir:
// 'fresh', the folder page's own, 'upgrade', the one that says how to move Tabularr, or 'none'.
procedure CheckOver(const Dir, PreviousDir, Expected: String);
var
  Said: String;
  Kind: String;
begin
  Rows := Rows + 1;
  Said := ProgramFolderRefusalOver(Dir, PreviousDir);
  if Said = '' then
    Kind := 'none'
  else if Said = ProgramFolderRefusal(Dir) then
    Kind := 'fresh'
  else if Pos('Remove Tabularr from this computer', Said) > 0 then
    Kind := 'upgrade'
  else
    Kind := 'another sentence';
  if Kind <> Expected then
    Failures := Failures + '  ' + Dir + ' over ' + PreviousDir + ': ' + Kind + ', not ' + Expected + #13#10;
end;

function InitializeSetup(): Boolean;
var
  Verdict: String;
  OutPath: String;
begin
  Failures := '';
  Rows := 0;

  Check('C:\Program Files\Tabularr', False);
  Check('C:\Program Files\Tabularr M' + #$00E9 + 'dias', False);
  Check('C:\Program Files\Tabularr ' + #$0424#$0438#$043B#$044C#$043C#$044B, False);
  Check('C:\Program Files\Tabularr ' + #$6771#$4EAC, False);
  Check('C:\Program Files\Tabularr ' + #$D83D#$DE00, False);
  Check('C:\Program Files\Tabularr 100%', False);
  Check('C:\Program Files\Tabularr a^b & c', False);
  Check('C:\Program Files\Tabularr %TEMP%', True);
  Check('C:\Program Files\Tabularr 100% %TEMP% a^b', True);
  Check('C:\Program Files\Tabularr %NOT A SETTING%', True);
  Check('C:\Program Files\%%', True);
  Check('C:\%TEMP%\Tabularr', True);

  CheckOver('C:\Program Files\Tabularr %TEMP%', '', 'fresh');
  CheckOver('C:\Program Files\Tabularr 100% %TEMP% a^b', 'C:\Program Files\Tabularr 100% %TEMP% a^b', 'upgrade');
  CheckOver('C:\Program Files\Tabularr %TEMP%', 'c:\program files\tabularr %temp%\', 'upgrade');
  CheckOver('C:\%TEMP%\Tabularr', 'C:\Program Files\Tabularr', 'fresh');
  CheckOver('C:\Program Files\Tabularr', 'C:\Program Files\Tabularr', 'none');

  if Failures = '' then
    Verdict := Format('PASS (%d rows)', [Rows])
  else
    Verdict := Format('FAIL (%d rows)', [Rows]) + #13#10 + Failures;

  OutPath := ExpandConstant('{param:OUT|' + ExpandConstant('{%TEMP}') + '\program-folder-check.txt}');
  SaveStringToFile(OutPath, Utf8Encode(Verdict) + #13#10, False);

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
