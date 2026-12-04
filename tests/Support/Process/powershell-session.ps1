<#
.SYNOPSIS
    Runs each script PowerShellSession sends on standard input, and answers on standard output.

.DESCRIPTION
    A line in is a script in base64 of its UTF-8. The answer is -Mark and what the script
    returned, in the same form. Each script runs in a scope of its own, so a function or a
    variable it defines is gone for the next one. Nothing here catches an error, because a catch
    also ends a script at an error it would have run past, so an error that ends a script ends
    this process.
#>
param([string] $Mark)

$ErrorActionPreference = 'Stop'
while ($null -ne ($TabularrSessionLine = [Console]::In.ReadLine())) {
    $global:LASTEXITCODE = 0
    $Error.Clear()
    $TabularrSessionScript = [ScriptBlock]::Create([Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($TabularrSessionLine)))
    $TabularrSessionAnswer = @(& $TabularrSessionScript) -join ' '
    [Console]::Out.Write($Mark + ' ' + [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($TabularrSessionAnswer)) + "`n")
}
