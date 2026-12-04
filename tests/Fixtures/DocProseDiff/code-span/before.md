# Settings storage

Every key is declared in `SettingsRegistry`, which names its store, its type and its
default. A key whose store is `file` is read with `Config::fileSettingBool()`, and
`Config::settingBool()` on one returns the registry default instead.

The store is decided once per key.
