<#
.SYNOPSIS
    The inbound rules Setup adds to Windows Firewall for Tabularr's port and its Server.

.DESCRIPTION
    Dot-sourced by post-install.ps1, which runs as an administrator. The rule named Tabularr allows
    TCP on the port Tabularr serves, which is server.port in config.json, so after a person changes
    server.port the next run of Setup moves the rule to the new port, and other devices on the
    network reach Tabularr there.

    The rule named Tabularr Server allows the same port for frankenphp.exe, the program that serves
    it, on the same profiles. Windows Firewall asks whether to allow a program the first time it
    listens when no rule names that program, and a port rule names none. On a clean Desktop install
    it asked at the first start of the Server, and added rules that block frankenphp.exe on Public
    networks, which win over the port rule, so other devices could not reach Tabularr on a network
    Windows calls Public. With this rule Windows does not ask and adds no rule.

    The rule named Tabularr PHP blocks connections from the network to php.exe, which runs the
    background runner, the task workers, and the scans. PHP on Windows opens a socket that listens
    on every address for a moment each time Tabularr reads a child process's output under a time
    limit, so without a rule that names php.exe Windows asked about it during the first scan and
    added rules of its own. php.exe takes no connection from the network, so the rule blocks, and
    Windows does not ask. The socket pair connects over loopback, which Windows Firewall does not
    filter, so the rule stops nothing Tabularr does.

    While Windows asked about a program with no rule, it added two rules of its own that block
    frankenphp.exe on Public networks, and those rules stay until someone deletes them, so they kept
    blocking Tabularr after a later Setup added this rule. Setup therefore removes every other
    inbound rule whose program is the frankenphp.exe it installs, whatever the rule's name or action,
    before it adds its own rules. It does the same for the php.exe it installs, for which Windows
    added rules named CLI during the first scan of an install from before the Tabularr PHP rule. The
    uninstaller removes every inbound rule for either program along with Setup's three rules, which
    remove-firewall-rules.ps1 does. A rule is matched by the program it names and never by its name,
    so no rule of another program, and no rule that names no program, is removed.

    The message about a held port gives the command that moves the rule by hand, which
    src/Core/Diagnostics/PortRole.php writes and which also needs an administrator.
#>

# The display names of the rules, which the uninstaller in tabularr.iss removes by the same names.
$TabularrFirewallRuleName = 'Tabularr'
$TabularrServerFirewallRuleName = 'Tabularr Server'
$TabularrPhpFirewallRuleName = 'Tabularr PHP'

# Adds the rule for $Port, or moves the rule an earlier run added to $Port when server.port changed
# since, and answers a line for Setup's log. A rule already on $Port is left as it is.
function Set-TabularrFirewallRule {
    param(
        [Parameter(Mandatory = $true)] [int] $Port
    )

    $rules = @(Get-NetFirewallRule -DisplayName $TabularrFirewallRuleName -ErrorAction SilentlyContinue)
    if ($rules.Count -eq 0) {
        New-NetFirewallRule -DisplayName $TabularrFirewallRuleName -Direction Inbound -Action Allow `
            -Protocol TCP -LocalPort $Port -Profile Any | Out-Null
        return "firewall rule added for TCP $Port"
    }

    $ports = @($rules | ForEach-Object { Get-NetFirewallPortFilter -AssociatedNetFirewallRule $_ } |
        ForEach-Object { "$($_.LocalPort)" } | Sort-Object -Unique)
    if ($ports.Count -eq 1 -and $ports[0] -eq "$Port") {
        return "firewall rule already allows TCP $Port"
    }

    Set-NetFirewallRule -DisplayName $TabularrFirewallRuleName -Protocol TCP -LocalPort $Port
    return "firewall rule moved from TCP $($ports -join ', ') to TCP $Port, because server.port is $Port"
}

# Adds the rule that allows $Program to take connections on $Port, or moves the rule an earlier run
# added to $Program and $Port when either changed since, and answers a line for Setup's log. It
# covers the profiles the port rule covers, so it opens Tabularr on no network the port rule does
# not, and a rule already on $Program and $Port is left as it is.
function Set-TabularrServerFirewallRule {
    param(
        [Parameter(Mandatory = $true)] [string] $Program,
        [Parameter(Mandatory = $true)] [int] $Port
    )

    $rules = @(Get-NetFirewallRule -DisplayName $TabularrServerFirewallRuleName -ErrorAction SilentlyContinue)
    if ($rules.Count -eq 0) {
        New-NetFirewallRule -DisplayName $TabularrServerFirewallRuleName -Direction Inbound -Action Allow `
            -Program $Program -Protocol TCP -LocalPort $Port -Profile Any | Out-Null
        return "firewall rule added for $Program on TCP $Port"
    }

    $programs = @($rules | ForEach-Object { Get-NetFirewallApplicationFilter -AssociatedNetFirewallRule $_ } |
        ForEach-Object { "$($_.Program)" } | Sort-Object -Unique)
    $ports = @($rules | ForEach-Object { Get-NetFirewallPortFilter -AssociatedNetFirewallRule $_ } |
        ForEach-Object { "$($_.LocalPort)" } | Sort-Object -Unique)
    # A path names one file whatever its letter case, so a case difference is no change.
    if ($programs.Count -eq 1 -and $programs[0] -ieq $Program -and $ports.Count -eq 1 -and $ports[0] -eq "$Port") {
        return "firewall rule already allows $Program on TCP $Port"
    }

    Set-NetFirewallRule -DisplayName $TabularrServerFirewallRuleName -Program $Program -Protocol TCP -LocalPort $Port
    return "firewall rule for the Server moved from $($programs -join ', ') on TCP $($ports -join ', ') to $Program on TCP $Port"
}

# The path a rule's program names, with its environment variables expanded and its quotes taken
# off, because a rule may name C:\Program Files as %ProgramFiles% and Windows writes the paths of
# its own rules in lowercase, so two paths are compared with -ieq after this.
function ConvertTo-TabularrFirewallProgramPath {
    param([string] $Program)

    return [Environment]::ExpandEnvironmentVariables($Program.Trim().Trim('"'))
}

# Removes every inbound rule whose program is $Program, whatever the rule's name, action, or
# profile, except the rules whose display name is in $Keep, and answers a line for Setup's log.
# Each rule is removed by its own name, which Windows keeps unique, because Windows gives its two
# rules for one program the same display name. The programs of every rule are read in one call and
# joined to their rules by the rule's name, because a read per rule takes minutes on the few
# hundred rules Windows 11 holds.
function Remove-TabularrProgramFirewallRules {
    param(
        [Parameter(Mandatory = $true)] [string] $Program,
        [string[]] $Keep = @()
    )

    $wanted = ConvertTo-TabularrFirewallProgramPath $Program
    $names = @(Get-NetFirewallApplicationFilter -ErrorAction SilentlyContinue |
        Where-Object { (ConvertTo-TabularrFirewallProgramPath "$($_.Program)") -ieq $wanted } |
        ForEach-Object { "$($_.InstanceID)" })
    $rules = @($names | ForEach-Object { Get-NetFirewallRule -Name $_ -ErrorAction SilentlyContinue } |
        Where-Object { "$($_.Direction)" -eq 'Inbound' -and $Keep -notcontains $_.DisplayName })
    if ($rules.Count -eq 0) {
        return "no other inbound firewall rule names $Program"
    }

    $removed = @($rules | ForEach-Object { "'$($_.DisplayName)' ($($_.Action))" })
    foreach ($rule in $rules) {
        Remove-NetFirewallRule -Name $rule.Name
    }
    return "removed $($rules.Count) inbound firewall rules for ${Program}: $($removed -join ', ')"
}

# Adds the rule that blocks connections from the network to $Program, or moves the rule an earlier
# run added to $Program when the install folder changed since, and answers a line for Setup's log.
# It names no port, because the socket PHP opens takes whichever port Windows gives it, and a rule
# already on $Program is left as it is.
function Set-TabularrPhpFirewallRule {
    param(
        [Parameter(Mandatory = $true)] [string] $Program
    )

    $rules = @(Get-NetFirewallRule -DisplayName $TabularrPhpFirewallRuleName -ErrorAction SilentlyContinue)
    if ($rules.Count -eq 0) {
        New-NetFirewallRule -DisplayName $TabularrPhpFirewallRuleName -Direction Inbound -Action Block `
            -Program $Program -Profile Any | Out-Null
        return "firewall rule added that blocks connections from the network to $Program"
    }

    $programs = @($rules | ForEach-Object { Get-NetFirewallApplicationFilter -AssociatedNetFirewallRule $_ } |
        ForEach-Object { "$($_.Program)" } | Sort-Object -Unique)
    # A path names one file whatever its letter case, so a case difference is no change.
    if ($programs.Count -eq 1 -and $programs[0] -ieq $Program) {
        return "firewall rule already blocks connections from the network to $Program"
    }

    Set-NetFirewallRule -DisplayName $TabularrPhpFirewallRuleName -Program $Program
    return "firewall rule for PHP moved from $($programs -join ', ') to $Program"
}
