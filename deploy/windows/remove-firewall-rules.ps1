<#
.SYNOPSIS
    Removes the Windows Firewall rules of an install of Tabularr, which the uninstaller runs.

.DESCRIPTION
    The rules are not installed files, so nothing else removes them, and an uninstall must not leave
    an allow rule on a port that another program may take later. It removes Setup's three rules,
    Tabularr, Tabularr Server, and Tabularr PHP, by their names, and then every other inbound rule
    whose program is the install's runtime\frankenphp\frankenphp.exe or runtime\frankenphp\php.exe,
    whatever its name. That includes the rules Windows added while it asked about frankenphp.exe,
    and the rules named CLI that it added while it asked about php.exe during the first scan of an
    install from before the Tabularr PHP rule. A rule of another program and a rule that names no
    program stay, whatever their names. Each step runs whether or not the one before it found a
    rule, so a missing rule stops nothing.

    It is a script rather than a -Command line in the .iss, so the folder reaches it as one quoted
    argument whatever characters its name holds.

.PARAMETER AppDir
    The folder of the install whose rules go, which is {app} in the uninstaller.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)] [string] $AppDir
)

$ErrorActionPreference = 'Continue'

. (Join-Path $PSScriptRoot 'firewall-rule.ps1')

Remove-NetFirewallRule -DisplayName $TabularrFirewallRuleName -ErrorAction SilentlyContinue
Remove-NetFirewallRule -DisplayName $TabularrServerFirewallRuleName -ErrorAction SilentlyContinue
Remove-NetFirewallRule -DisplayName $TabularrPhpFirewallRuleName -ErrorAction SilentlyContinue
foreach ($program in @('frankenphp.exe', 'php.exe')) {
    $path = Join-Path $AppDir "runtime\frankenphp\$program"
    try {
        Remove-TabularrProgramFirewallRules -Program $path
    } catch {
        Write-Output "could not remove the firewall rules for ${path}: $($_.Exception.Message)"
    }
}
exit 0
