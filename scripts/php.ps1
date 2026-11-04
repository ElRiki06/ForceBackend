[CmdletBinding(PositionalBinding=$false)]
param(
    [Parameter(Position=0,ValueFromRemainingArguments=$true)][string[]]$PhpArguments,
    [Parameter(ValueFromPipeline=$true)][AllowEmptyString()][string]$StdinText
)
$ErrorActionPreference='Stop'
$root=Split-Path $PSScriptRoot -Parent
$runtimeIni=Join-Path $root '.runtime/php.ini'
$previousPhpRc=[Environment]::GetEnvironmentVariable('PHPRC','Process')
try {
    # Artisan serve starts PHP again without -c; children must use this same INI.
    $env:PHPRC=$runtimeIni
    if ($PSBoundParameters.ContainsKey('StdinText')) {
        $StdinText | & php -c $runtimeIni @PhpArguments
    } else {
        & php -c $runtimeIni @PhpArguments
    }
    $runtimeExitCode=$LASTEXITCODE
} finally {
    [Environment]::SetEnvironmentVariable('PHPRC',$previousPhpRc,'Process')
}
exit $runtimeExitCode
