// Whether Tabularr can be installed in a program folder, as a function of its path.
//
// tabularr.iss asks this on the folder page, before the wizard leaves it, and again before
// anything is written, which is the only check a silent install with /DIR= meets.
// program-folder-check.iss runs a table of cases through this same copy, so the rule is proved
// without installing anything, and Tests\Unit\Deployment\ProgramFolderNameTest holds that
// table's required rows.
//
// Windows reads the text between two percent signs in a program's path, such as %TEMP%, as the
// name of one of its settings, and puts the setting's value in its place when it starts that
// program. The service manager does it with the service's path, which it keeps as an expandable
// string, and the service then fails to start with "The system cannot find the file
// specified". Tabularr cannot prevent that, so such a folder is refused. A single percent sign,
// as in "100%", reads as itself and is allowed. Letters outside English, such as an accented,
// a Cyrillic, or a Japanese letter, and an emoji are allowed, because Tabularr starts from
// such a folder.

// The sentence that says why Setup cannot install into Dir, or '' when it can.
function ProgramFolderRefusal(const Dir: String): String;
var
  First: Integer;
begin
  Result := '';
  First := Pos('%', Dir);
  if (First > 0) and (Pos('%', Copy(Dir, First + 1, Length(Dir))) > 0) then
    Result := 'Choose a folder whose name has no more than one percent sign, because Windows reads '
      + 'the text between two percent signs, such as %TEMP%, as the name of one of its settings and '
      + 'puts that setting''s value in its place when it starts Tabularr, so Tabularr could not start '
      + 'from this folder.';
end;

// The sentence that says why Setup cannot install into Dir before it writes anything, or '' when
// it can. PreviousDir is the folder the install being upgraded is in, or '' on a fresh install.
//
// An install made before Setup refused such a folder can sit in one, and an upgrade skips the
// folder page and keeps the folder, so the person cannot choose another one there. The sentence
// for that case says how to move Tabularr instead: Remove on the Existing installation page,
// which keeps the library and settings unless the person checks the box that deletes them, and
// then a fresh install, whose folder page offers any folder. A silent install given /DIR= of
// another refused folder is a fresh choice of folder and keeps the first sentence.
function ProgramFolderRefusalOver(const Dir, PreviousDir: String): String;
begin
  Result := ProgramFolderRefusal(Dir);
  if (Result <> '') and (PreviousDir <> '')
    and (CompareText(RemoveBackslashUnlessRoot(Dir), RemoveBackslashUnlessRoot(PreviousDir)) = 0) then
    Result := 'Tabularr is installed in ' + Dir + ', a folder whose name has two percent signs, '
      + 'and it cannot start from there, because Windows reads the text between two percent signs, '
      + 'such as %TEMP%, as the name of one of its settings and puts that setting''s value in its '
      + 'place when it starts Tabularr. To move Tabularr to another folder, run Setup again and '
      + 'choose "Remove Tabularr from this computer" on its first page, which keeps your library and '
      + 'settings, and then run Setup once more and choose a folder whose name has no more than one '
      + 'percent sign.';
end;
