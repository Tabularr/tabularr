// The install shape a run of Setup starts from, as a function of what it is told.
//
// tabularr.iss asks the machine and passes the answers in. install-shape-check.iss runs a
// table of cases through this same copy, so the rule is proved without installing anything,
// and Tests\Unit\Deployment\InstallShapeDefaultTest holds that table's required rows.
//
// The order is an explicit /SHAPE=, then the older /MODE= words, then whatever supervisor is
// registered, so an upgrade keeps the shape it finds. Only a fresh install reaches the
// default, which is the Desktop shape: it sees every drive the signed-in user sees and needs
// no account set up, and the service cannot see a mapped drive or a RaiDrive, rclone or
// Google Drive mount. docs/NETWORK_STORAGE.md carries the measurements.
//
// A fresh install that cannot name a signed-in user takes the service. That is Setup run as
// SYSTEM with nobody at the console, by a deployment tool, where a per-user task would have
// no session to run in.
//
// /MODE= is read as a migration of the command line. `logon` and `app` both name installs
// that are now the one Desktop shape, and an unattended script written against the older
// installer must not change a machine's shape because its argument stopped being recognized.
function ChooseInstallShape(const ShapeParam, ModeParam: String;
  LogonTaskRegistered, ServiceRegistered, SessionUserKnown: Boolean): String;
var
  Asked: String;
begin
  Result := LowerCase(ShapeParam);
  if (Result = 'desktop') or (Result = 'service') then
    Exit;

  Asked := LowerCase(ModeParam);
  if Asked = 'service' then
  begin
    Result := 'service';
    Exit;
  end;
  if (Asked = 'logon') or (Asked = 'app') or (Asked = 'desktop') then
  begin
    Result := 'desktop';
    Exit;
  end;

  if LogonTaskRegistered then
  begin
    Result := 'desktop';
    Exit;
  end;
  if ServiceRegistered then
  begin
    Result := 'service';
    Exit;
  end;

  if SessionUserKnown then
    Result := 'desktop'
  else
    Result := 'service';
end;
