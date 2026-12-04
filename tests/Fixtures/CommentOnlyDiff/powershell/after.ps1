<#
    Registers the Windows service and starts it.
#>
param(
    [string] $ServiceName = 'LibraryService'
)

# The binary is copied before the service is registered.
Stop-Service -Name $ServiceName -ErrorAction SilentlyContinue
