$ErrorActionPreference='Stop'
$root=Split-Path $PSScriptRoot -Parent
New-Item -ItemType Directory -Force (Join-Path $root '.runtime') | Out-Null
$ini=& php --ini
$line=$ini | Select-String 'Loaded Configuration File:'
$path=($line.ToString() -replace '^.*Loaded Configuration File:\s*','').Trim()
if(!(Test-Path -LiteralPath $path)){throw 'Configure PHP first.'}
$content=Get-Content -LiteralPath $path -Raw
foreach($extension in @('zip','fileinfo','pdo_pgsql','pgsql','pdo_sqlite','sqlite3')){
 if(!(& php -r "echo extension_loaded('$extension') ? 'yes' : 'no';" | Select-String '^yes$')){$content+="`nextension=$extension"}
}
Set-Content (Join-Path $root '.runtime/php.ini') $content
Write-Output 'Backend-local PHP configuration prepared; global php.ini unchanged.'
