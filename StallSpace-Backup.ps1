$ErrorActionPreference = 'Stop'

# Run from the StallSpace Laravel project root (the folder containing artisan).
$projectRoot = (Get-Location).Path
if (-not (Test-Path -LiteralPath (Join-Path $projectRoot 'artisan') -PathType Leaf)) {
    throw 'Open PowerShell in the StallSpace project root, then run this script.'
}

$backupDirectory = 'C:\laragon\backups'
$mysqldumpExe = 'C:\laragon\bin\mysql\mysql-8.0.30-winx64\bin\mysqldump.exe'
if (-not (Test-Path -LiteralPath $mysqldumpExe -PathType Leaf)) {
    throw "mysqldump.exe not found: $mysqldumpExe"
}
New-Item -ItemType Directory -Path $backupDirectory -Force | Out-Null

$expectedTables = @(
    'additional_rental_charges','administrator','audit_logs','cache','cache_locks',
    'failed_jobs','installment_schedule','installment_schedule_items','job_batches',
    'jobs','market_staff','market_staff_blocks','migrations','notifications','payment',
    'payment_receipt_sequence','reservation','reservation_request_stall',
    'reservation_requests','reservation_stall','stall','super_admins','system_settings',
    'vendor','vendor_accounts','vendor_activation_challenges','vendor_approval_requests',
    'vendor_document','vendor_self_registration_requests'
)

Write-Host 'Reading the active Laravel database connection...'
$connectionOutput = @(& php artisan tinker --execute="echo 'STALLSPACE_CONNECTION:' . config('database.default') . PHP_EOL;" 2>&1)
if ($LASTEXITCODE -ne 0) {
    $connectionOutput | ForEach-Object { Write-Host $_ }
    throw 'Could not read Laravel database connection.'
}
$connectionText = ($connectionOutput | ForEach-Object { [string] $_ }) -join "`n"
$connectionMatches = [regex]::Matches($connectionText, '(?m)^STALLSPACE_CONNECTION:([A-Za-z0-9_]+)\s*$')
if ($connectionMatches.Count -ne 1) { throw 'Unexpected Laravel connection output.' }
$connectionName = $connectionMatches[0].Groups[1].Value

$configExpression = "echo 'STALLSPACE_CONFIG:' . json_encode(['host' => config('database.connections.$connectionName.host'), 'port' => config('database.connections.$connectionName.port'), 'database' => config('database.connections.$connectionName.database'), 'username' => config('database.connections.$connectionName.username'), 'server_version' => DB::selectOne('SELECT VERSION() AS version')->version]) . PHP_EOL;"
$configOutput = @(& php artisan tinker --execute=$configExpression 2>&1)
if ($LASTEXITCODE -ne 0) {
    $configOutput | ForEach-Object { Write-Host $_ }
    throw 'Could not read Laravel database settings or connect to MySQL.'
}
$configText = ($configOutput | ForEach-Object { [string] $_ }) -join "`n"
$configMatches = [regex]::Matches($configText, '(?m)^STALLSPACE_CONFIG:(\{[^\r\n]*\})\s*$')
if ($configMatches.Count -ne 1) { throw 'Unexpected Laravel configuration output.' }
try { $dbConfig = $configMatches[0].Groups[1].Value | ConvertFrom-Json -ErrorAction Stop }
catch { throw 'Could not parse Laravel database configuration.' }

if ($dbConfig.database -ne 'stall_reservation_db') {
    throw "Safety check failed: configured database is '$($dbConfig.database)', not stall_reservation_db."
}
foreach ($setting in @('host','port','username','server_version')) {
    if ([string]::IsNullOrWhiteSpace([string] $dbConfig.$setting)) {
        throw "Required database setting '$setting' is missing."
    }
}

$backupPath = Join-Path $backupDirectory ("stall_reservation_db_{0}.sql" -f (Get-Date -Format 'yyyyMMdd_HHmmss'))
$projectFullPath = [System.IO.Path]::GetFullPath($projectRoot).TrimEnd('\') + '\'
$backupFullPath = [System.IO.Path]::GetFullPath($backupPath)
if ($backupFullPath.StartsWith($projectFullPath, [System.StringComparison]::OrdinalIgnoreCase)) {
    throw 'Backup destination must be outside the project directory.'
}
if (Test-Path -LiteralPath $backupFullPath) { throw 'Backup file already exists; refusing to overwrite it.' }

Write-Host ''
Write-Host 'Database: stall_reservation_db'
Write-Host "Host: $($dbConfig.host):$($dbConfig.port)"
Write-Host "Backup: $backupFullPath"
Write-Warning 'Keep application writes stopped while the backup is created.'
Write-Host 'MySQL will prompt for the database password; it will not be displayed.'

$dumpArgs = @(
    "--host=$($dbConfig.host)", "--port=$($dbConfig.port)",
    "--user=$($dbConfig.username)", '--password',
    '--single-transaction','--quick','--routines','--triggers','--events',
    '--hex-blob','--no-tablespaces','stall_reservation_db',
    "--result-file=$backupFullPath"
)
& $mysqldumpExe @dumpArgs
$dumpExitCode = $LASTEXITCODE
if ($dumpExitCode -ne 0) { throw "mysqldump failed with exit code $dumpExitCode. Do not use this backup." }
if (-not (Test-Path -LiteralPath $backupFullPath -PathType Leaf)) { throw 'Backup file was not created.' }
if ((Get-Item -LiteralPath $backupFullPath).Length -le 0) { throw 'Backup file is empty.' }

Write-Host 'Checking dump header and expected table definitions...'
$headerText = (Get-Content -LiteralPath $backupFullPath -TotalCount 30) -join "`n"
if ($headerText -notmatch '-- Host: .*Database:\s*stall_reservation_db\b') {
    throw 'Dump header does not identify stall_reservation_db.'
}
$versionMatch = [regex]::Match($headerText, '(?m)^-- Server version\s+([^\s]+)')
if (-not $versionMatch.Success) { throw 'Could not read server version from dump header.' }
if ($versionMatch.Groups[1].Value -ne [string] $dbConfig.server_version) {
    throw "Dump server version '$($versionMatch.Groups[1].Value)' differs from queried version '$($dbConfig.server_version)'."
}
foreach ($tableName in $expectedTables) {
    $pattern = '^CREATE TABLE `' + [regex]::Escape($tableName) + '`'
    if (-not (Select-String -LiteralPath $backupFullPath -Pattern $pattern -Quiet)) {
        throw "Backup is missing table definition: $tableName"
    }
}

$fileInfo = Get-Item -LiteralPath $backupFullPath
Write-Host ''
Write-Host 'BACKUP FILE CHECKS PASSED' -ForegroundColor Green
Write-Host "File: $($fileInfo.FullName)"
Write-Host ("Size: {0:N2} MB" -f ($fileInfo.Length / 1MB))
Write-Host "Expected tables found: $($expectedTables.Count)/$($expectedTables.Count)"
Write-Host 'Routines, triggers, and events were requested.'
Write-Warning 'File checks do not prove restorability. Run the separate restore-test script before migrations.'
