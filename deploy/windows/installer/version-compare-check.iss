; Runs the PHP suite's version-ordering fixture table through the REAL Pascal comparator.
;
; This is not an installer. It compiles a throwaway executable whose InitializeSetup runs
; the table and then returns False, so nothing is ever installed. Compile it and run the
; resulting exe:
;
;   & "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe" deploy\windows\installer\version-compare-check.iss
;   & .\deploy\windows\installer\dist-check\version-compare-check.exe /VERYSILENT /SUPPRESSMSGBOXES /OUT=result.txt
;   Get-Content result.txt
;
; The verdict is written to /OUT= (default %TEMP%\version-compare-check.txt) as well as
; shown in a message box, so the run can be scripted: a green run writes "PASS (n rows)",
; a red one names every row that disagreed. Reading the exit code is NOT enough - Setup
; exits 1 for "InitializeSetup returned False" whether the table passed or failed.
;
; tabularr.iss judges upgrade, downgrade and reinstall before any PHP exists on the
; machine. Its comparison, CompareVersions in version-compare.iss, mirrors AppVersion's rule:
; the three release numbers and then the build number. The rows are gated against the PHP
; provider by Tests\Unit\Deployment\VersionCompareParityTest, which fails the build if either
; side gains, loses or edits a row, and this executable proves the Pascal side produces those
; answers.
;
; That test parses the Check() lines. Keep them one per line, in the shape
; `Check('a', 'b', n);`, or the parity gate stops seeing them.

#define OutputDir "dist-check"

[Setup]
AppName=Version compare check
AppVersion=1.0
DefaultDirName={tmp}\version-compare-check
OutputDir={#OutputDir}
OutputBaseFilename=version-compare-check
; Nothing is installed and nothing needs elevating, because this exe prints a result.
PrivilegesRequired=lowest
Uninstallable=no
CreateAppDir=no
DisableStartupPrompt=yes

[Code]
#include "version-compare.iss"

var
  Failures: String;
  Rows: Integer;

procedure Check(const A, B: String; Expected: Integer);
var
  Actual: Integer;
begin
  Rows := Rows + 1;

  Actual := CompareVersions(A, B);
  if Actual <> Expected then
    Failures := Failures + Format('  compare(%s, %s) = %d, expected %d', [A, B, Actual, Expected]) + #13#10;

  // Antisymmetry, asserted rather than assumed, which is the row the PHP test checks in
  // reverse. A comparator that is not the negation of itself sorts differently depending on
  // argument order, and the wizard calls it one way round.
  Actual := CompareVersions(B, A);
  if Actual <> -Expected then
    Failures := Failures + Format('  compare(%s, %s) = %d, expected %d', [B, A, Actual, -Expected]) + #13#10;
end;

function InitializeSetup(): Boolean;
var
  Verdict: String;
  OutPath: String;
begin
  Failures := '';
  Rows := 0;

  Check('0.1.0-beta', '0.1.0-beta', 0);
  Check('0.1.1-beta', '0.1.0-beta', 1);
  Check('0.1.0-beta', '0.1.1-beta', -1);
  Check('0.2.0-beta', '0.1.9-beta', 1);
  Check('1.0.0', '0.99.99', 1);
  Check('0.10.0-beta', '0.9.0-beta', 1);
  Check('0.1.0', '0.1.0-beta', 0);
  Check('0.2.0-alpha', '0.1.0-beta', 1);
  Check('v0.2.0', '0.1.0', 1);
  Check('0.1.0+build9', '0.1.0', 0);
  Check('0.1.0.19583-beta', '0.1.0.19574-beta', 1);
  Check('0.1.0.19574-beta', '0.1.0.19574-beta', 0);
  Check('0.1.0.19574-beta', '0.1.0.19583-beta', -1);
  Check('0.1.0.2000', '0.1.0.1845', 1);
  Check('0.1.0.1845-beta', '0.1.0-beta', 1);
  Check('0.1.0.1845', '0.1.0.1845-beta', 0);
  Check('0.1.1.5', '0.1.0.9999', 1);
  Check('0.1.0.abc', '0.1.0', 0);
  Check('0.1.0.99999999999', '0.1.0.1', -1);
  Check('0.1.0.5.9', '0.1.0.5', 0);
  Check('0.2', '0.1.9', 1);
  Check('not-a-version', '0.0.1', -1);
  Check('', '0.0.1', -1);
  Check('1.$FF.0', '1.10.0', -1);
  Check('1.+3.0', '1.1.0', -1);
  Check('1.99999999999.0', '1.1.0', -1);

  if Failures = '' then
    Verdict := Format('PASS (%d rows)', [Rows])
  else
    Verdict := Format('FAIL (%d rows)', [Rows]) + #13#10 + Failures;

  // The file is the scriptable answer and the box is for someone who double-clicked it.
  // Setup's exit code cannot carry the verdict, because returning False from here is exit 1
  // whether the table passed or failed.
  OutPath := ExpandConstant('{param:OUT|' + ExpandConstant('{%TEMP}') + '\version-compare-check.txt}');
  SaveStringToFile(OutPath, Verdict + #13#10, False);

  if Failures = '' then
    MsgBox(Verdict, mbInformation, MB_OK)
  else
    MsgBox(Verdict, mbError, MB_OK);

  // Always False, because this is a test harness rather than an installer.
  Result := False;
end;
