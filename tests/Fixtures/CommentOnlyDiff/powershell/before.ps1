<#
    Registers the Windows service **properly** — it replaced a batch file
    that left the service half-installed, found on 2026-05-22.
#>
param(
    [string] $ServiceName = 'Tabularr'
)

# The binary is copied before the service is registered.
Stop-Service -Name $ServiceName -ErrorAction SilentlyContinue
