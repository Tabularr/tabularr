// Version ordering for the Inno Setup wizard and the release update feed.
//
// It is Pascal only and carries no section header. This file is #included from inside a
// [Code] section, by tabularr.iss and by version-compare-check.iss, so it has no
// `[Code]` line of its own and every comment here uses `//` rather than `;`.
//
// CompareVersions mirrors App\Core\AppVersion::compare(), which orders the numeric SemVer core
// and then the build number, with the release channel ignored. One implementation cannot be
// shared, because this runs before any PHP exists on the target machine, so the rule is written
// twice and gated:
//
//   * the fixture table lives in Tests\Unit\Core\AppVersionTest::versionOrderingProvider()
//   * version-compare-check.iss runs that table through this file
//   * Tests\Unit\Deployment\VersionCompareParityTest asserts the two tables are identical
//
// A row added on the PHP side fails the build until it is added here, and compiling
// version-compare-check.iss proves the rows hold. This file is the only copy of the Pascal
// implementation.
//
// AppVersion::compare()'s docblock argues why the channel is ignored. With it honored,
// dropping "-beta" at 1.0 would make an identical build look like an upgrade, and a plain
// string comparison cannot order two pre-release versions at all.

// '0.2.0-beta' becomes '0.2.0'. A leading 'v' is tolerated, because the app's display form
// carries one and it will be pasted somewhere that reaches this.
function VersionCore(const Version: String): String;
var
  I: Integer;
  Ch: Char;
begin
  Result := Trim(Version);
  if (Length(Result) > 0) and ((Result[1] = 'v') or (Result[1] = 'V')) then
    Result := Copy(Result, 2, Length(Result) - 1);

  for I := 1 to Length(Result) do
  begin
    Ch := Result[I];
    // '-' starts the pre-release identifier and '+' the build metadata, and neither is part
    // of the version's identity here.
    if (Ch = '-') or (Ch = '+') then
    begin
      Result := Copy(Result, 1, I - 1);
      Break;
    end;
  end;
end;

// Segment Index, one-based, of a dotted core, or 0 when it is absent or not a number.
//
// A malformed version therefore sorts as 0.0.0, the oldest thing there is, so bad input is
// never read as newer, which is the direction that launches an installer.
//
// StrToIntDef alone is not the rule PHP applies. Delphi string-to-integer conversion accepts
// things a version segment has no business containing, and each one made this side disagree
// with AppVersion::segment():
//
//   '$FF'          gives 255, as a hex literal.     PHP gives 0.
//   '0xFF'         gives 255, as a hex literal.     PHP gives 0.
//   '+3'           gives 3, as a signed number.     PHP gives 0.
//   '99999999999'  gives 0, on 32-bit overflow.     PHP gives 99999999999.
//
// The first three let a hand-edited manifest order differently in the wizard than in the
// app. The last is the dangerous direction, because PHP would call such a feed the newest
// release and this code would call the same string the oldest. The digits are therefore
// checked explicitly here, and PHP caps the length to match the overflow, after which both
// sides answer 0 for every row above.
//
// StrToIntDef does the conversion, and by then the string is known to be a short run of
// plain digits, which is the only input the two languages agree on.
function VersionSegment(const Core: String; Index: Integer): Integer;
var
  Rest: String;
  Dot: Integer;
  I: Integer;
begin
  Rest := Core;
  for I := 1 to Index - 1 do
  begin
    Dot := Pos('.', Rest);
    if Dot = 0 then
    begin
      Result := 0;
      Exit;
    end;
    Rest := Copy(Rest, Dot + 1, Length(Rest) - Dot);
  end;

  Dot := Pos('.', Rest);
  if Dot > 0 then
    Rest := Copy(Rest, 1, Dot - 1);

  Rest := Trim(Rest);
  Result := 0;

  // 9 digits is the cap PHP mirrors, because it is what fits in the Integer StrToIntDef
  // parses into.
  if (Length(Rest) = 0) or (Length(Rest) > 9) then
    Exit;

  for I := 1 to Length(Rest) do
  begin
    if (Rest[I] < '0') or (Rest[I] > '9') then
      Exit;
  end;

  Result := StrToIntDef(Rest, 0);
end;

// Spaceship semantics: -1 when A is older, 0 for the same build and 1 when A is newer.
//
// It compares the three release numbers and then the build number, the fourth segment, which
// AppVersion::BUILD stamps at package time as in '0.1.0.1845-beta'. A higher build of the same
// release is newer, so the update feed offers a release built again with the same version and
// the maintenance page calls it an upgrade. A missing build number is 0 and a fifth segment is
// never read. The loop below reads four segments on this side and AppVersion::core() reads the
// same four on the other, and the 0.1.0.nnnn rows in version-compare-check.iss hold the two
// together.
function CompareVersions(const A, B: String): Integer;
var
  I, Left, Right: Integer;
  CoreA, CoreB: String;
begin
  CoreA := VersionCore(A);
  CoreB := VersionCore(B);
  Result := 0;

  for I := 1 to 4 do
  begin
    Left := VersionSegment(CoreA, I);
    Right := VersionSegment(CoreB, I);
    if Left > Right then
    begin
      Result := 1;
      Exit;
    end;
    if Left < Right then
    begin
      Result := -1;
      Exit;
    end;
  end;
end;
