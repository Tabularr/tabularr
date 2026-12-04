; Runs the install-shape cases through the REAL Pascal rule in install-shape.iss.
;
; This is not an installer. It compiles a throwaway executable whose InitializeSetup runs the
; table and then returns False, so nothing is ever installed. Compile it and run the result:
;
;   & "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe" deploy\windows\installer\install-shape-check.iss
;   & .\deploy\windows\installer\dist-check\install-shape-check.exe /VERYSILENT /SUPPRESSMSGBOXES /OUT=result.txt
;   Get-Content result.txt
;
; The verdict goes to /OUT=, default %TEMP%\install-shape-check.txt, and to a message box
; only when no /OUT= is given. A green run writes "PASS (n rows)" and a red one names every
; row that disagreed. The exit code carries no verdict, because Setup exits 1 whenever
; InitializeSetup returns False.
;
; Tests\Unit\Deployment\InstallShapeDefaultTest parses the Check() lines and requires the
; rows that pin the default, so keep them one per line in the shape
; `Check('shape', 'mode', task, service, user, 'expected');`.

#define OutputDir "dist-check"

[Setup]
AppName=Install shape check
AppVersion=1.0
DefaultDirName={tmp}\install-shape-check
OutputDir={#OutputDir}
OutputBaseFilename=install-shape-check
; Nothing is installed and nothing needs elevating, because this exe prints a result.
PrivilegesRequired=lowest
Uninstallable=no
CreateAppDir=no
DisableStartupPrompt=yes

[Code]
#include "install-shape.iss"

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

procedure Check(const ShapeParam, ModeParam: String; Task, Service, User: Boolean; const Expected: String);
var
  Actual: String;
begin
  Rows := Rows + 1;
  Actual := ChooseInstallShape(ShapeParam, ModeParam, Task, Service, User);
  // The Format arguments stay on the line they belong to, because a line inside [Code] that
  // opens with '[' is read by the compiler as a section tag.
  if Actual <> Expected then
    Failures := Failures + Format('  shape=%s mode=%s task=%s service=%s user=%s gave %s, expected %s', [ShapeParam, ModeParam, Flag(Task), Flag(Service), Flag(User), Actual, Expected]) + #13#10;
end;

function InitializeSetup(): Boolean;
var
  Verdict: String;
  OutPath: String;
begin
  Failures := '';
  Rows := 0;

  Check('', '', False, False, True, 'desktop');
  Check('', '', False, False, False, 'service');
  Check('', '', False, True, True, 'service');
  Check('', '', False, True, False, 'service');
  Check('', '', True, False, True, 'desktop');
  Check('', '', True, False, False, 'desktop');
  Check('service', '', False, False, True, 'service');
  Check('service', '', True, False, True, 'service');
  Check('desktop', '', False, True, True, 'desktop');
  Check('desktop', '', False, False, False, 'desktop');
  Check('SERVICE', '', False, False, True, 'service');
  Check('', 'service', False, False, True, 'service');
  Check('', 'logon', False, True, True, 'desktop');
  Check('', 'app', False, True, True, 'desktop');
  Check('', 'desktop', False, True, True, 'desktop');
  Check('desktop', 'service', False, False, True, 'desktop');
  Check('bogus', '', False, True, True, 'service');
  Check('bogus', 'bogus', False, False, True, 'desktop');

  if Failures = '' then
    Verdict := Format('PASS (%d rows)', [Rows])
  else
    Verdict := Format('FAIL (%d rows)', [Rows]) + #13#10 + Failures;

  OutPath := ExpandConstant('{param:OUT|' + ExpandConstant('{%TEMP}') + '\install-shape-check.txt}');
  SaveStringToFile(OutPath, Verdict + #13#10, False);

  // The box is for someone who double-clicked the exe, and a run given /OUT= is a script.
  // Neither /SUPPRESSMSGBOXES nor WizardSilent keeps a red verdict's box from waiting
  // forever here, measured with Inno Setup 6.7.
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
