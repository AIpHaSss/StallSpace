$ErrorActionPreference = 'Stop'

# Run from the StallSpace Laravel project root (the folder containing artisan).
$projectRoot = (Get-Location).Path
if (-not (Test-Path -LiteralPath (Join-Path $projectRoot 'artisan') -PathType Leaf)) {
    throw 'Open PowerShell in the StallSpace project root, then run this script.'
}

if ([string]::IsNullOrWhiteSpace($env:LOCALAPPDATA)) {
    throw 'LOCALAPPDATA is not set; backup stopped.'
}
$backupDirectory = Join-Path $env:LOCALAPPDATA 'StallSpaceBackups\PreMigration'
$mysqldumpExeSetting = $env:STALLSPACE_MYSQLDUMP_EXE
if ([string]::IsNullOrWhiteSpace($mysqldumpExeSetting)) {
    $mysqldumpCommand = Get-Command 'mysqldump.exe' -CommandType Application -ErrorAction SilentlyContinue |
        Select-Object -First 1
    if ($null -eq $mysqldumpCommand) {
        throw 'mysqldump.exe was not found. Set STALLSPACE_MYSQLDUMP_EXE or add the required MySQL client to PATH.'
    }
    $mysqldumpExe = $mysqldumpCommand.Source
} else {
    $mysqldumpExe = [Environment]::ExpandEnvironmentVariables($mysqldumpExeSetting)
    if (-not (Test-Path -LiteralPath $mysqldumpExe -PathType Leaf)) {
        throw 'STALLSPACE_MYSQLDUMP_EXE does not identify an existing mysqldump.exe; backup stopped.'
    }
}
$expectedMySqlVersion = '8.0.46'
if (-not (Test-Path -LiteralPath $mysqldumpExe -PathType Leaf)) {
    throw 'The discovered mysqldump.exe is unavailable; backup stopped.'
}

$clientVersionOutput = @(& $mysqldumpExe --no-defaults --version 2>&1)
$clientVersionExitCode = $LASTEXITCODE
if ($clientVersionExitCode -ne 0) {
    throw 'Could not verify the mysqldump client version; backup stopped.'
}
$clientVersionText = ($clientVersionOutput | ForEach-Object { [string] $_ }) -join ' '
$clientVersionMatch = [regex]::Match($clientVersionText, '(?i)\bVer\s+(\d+\.\d+\.\d+)\b')
if (-not $clientVersionMatch.Success) {
    throw "Unsupported mysqldump client version; MySQL $expectedMySqlVersion is required."
}
$clientVersion = $clientVersionMatch.Groups[1].Value
if ($clientVersion -cne $expectedMySqlVersion) {
    throw "Incompatible mysqldump client version '$clientVersion' for the local MySQL $expectedMySqlVersion server; backup stopped."
}

# Pre-migration manifest: the 37 expected tables before the four post-migration tables.
$expectedTables = @(
    'additional_rental_charges','administrator','audit_logs','cache',
    'cache_locks','delinquency_cases','failed_jobs','installment_schedule',
    'installment_schedule_items','job_batches','jobs','market_staff',
    'market_staff_activation_tokens','market_staff_blocks','migrations','notifications',
    'payment','payment_receipt_sequence','rental_admin_email_deliveries',
    'rental_contract_requirements','rental_notification_deliveries',
    'rental_summary_endorsement_stalls','rental_summary_review_cycles',
    'rental_summary_staff_endorsements','reservation','reservation_request_stall',
    'reservation_requests','reservation_stall','stall','super_admins',
    'system_settings','vendor','vendor_accounts','vendor_activation_challenges',
    'vendor_approval_requests','vendor_document','vendor_self_registration_requests'
)

$mysqlHost = '127.0.0.1'
$mysqlPort = 3306
$sourceDatabase = 'stall_reservation_db'
if ($mysqlHost -cne '127.0.0.1' -or $mysqlPort -ne 3306 -or
    $sourceDatabase -cne 'stall_reservation_db') {
    throw 'Backup connection is not the approved local source; backup stopped.'
}
$mysqlUsername = Read-Host 'MySQL username for the local source database'
if ([string]::IsNullOrWhiteSpace($mysqlUsername)) {
    throw 'A MySQL username is required; backup stopped.'
}

New-Item -ItemType Directory -Path $backupDirectory -Force | Out-Null

$backupPath = Join-Path $backupDirectory ("stall_reservation_db_pre_migration_{0}.sql" -f (Get-Date -Format 'yyyyMMdd_HHmmss'))
$projectFullPath = [System.IO.Path]::GetFullPath($projectRoot).TrimEnd('\') + '\'
$backupFullPath = [System.IO.Path]::GetFullPath($backupPath)
if ($backupFullPath.StartsWith($projectFullPath, [System.StringComparison]::OrdinalIgnoreCase)) {
    throw 'Backup destination must be outside the project directory.'
}
if (Test-Path -LiteralPath $backupFullPath) { throw 'Backup file already exists; refusing to overwrite it.' }
$temporaryFileName = '.{0}.{1}.partial' -f
    [System.IO.Path]::GetFileNameWithoutExtension($backupFullPath),
    [guid]::NewGuid().ToString('N')
$temporaryFullPath = [System.IO.Path]::GetFullPath((Join-Path $backupDirectory $temporaryFileName))

Write-Host ''
Write-Host 'Backup mode: PRE-MIGRATION (37-table manifest)'
Write-Host "Database: $sourceDatabase"
Write-Host "Host: $($mysqlHost):$($mysqlPort)"
Write-Host "Final backup (published after validation): $backupFullPath"
Write-Warning 'Keep application writes stopped while the backup is created.'
Write-Host 'MySQL will prompt for the database password; it will not be displayed.'

$temporaryFileCreated = $false
$backupPublished = $false
$temporaryStream = $null
try {
    $temporaryStream = [System.IO.File]::Open(
        $temporaryFullPath,
        [System.IO.FileMode]::CreateNew,
        [System.IO.FileAccess]::Write,
        [System.IO.FileShare]::None
    )
    $temporaryFileCreated = $true
    $temporaryStream.Dispose()
    $temporaryStream = $null

    $dumpArgs = @(
        '--no-defaults','--protocol=TCP',
        "--host=$mysqlHost","--port=$mysqlPort",
        "--user=$mysqlUsername",'--password',
        '--single-transaction','--quick','--routines','--triggers','--events',
        '--hex-blob','--no-tablespaces',$sourceDatabase,
        "--result-file=$temporaryFullPath"
    )
    & $mysqldumpExe @dumpArgs
    $dumpExitCode = $LASTEXITCODE
    if ($dumpExitCode -ne 0) {
        throw "mysqldump failed with exit code $dumpExitCode; temporary output will be discarded."
    }
    if (-not (Test-Path -LiteralPath $temporaryFullPath -PathType Leaf)) {
        throw 'Temporary dump file was not created; backup stopped.'
    }
    if ((Get-Item -LiteralPath $temporaryFullPath).Length -le 0) {
        throw 'Temporary dump file is empty; backup stopped.'
    }

    Write-Host 'Checking dump header and expected table definitions...'
    $headerText = (Get-Content -LiteralPath $temporaryFullPath -TotalCount 30) -join "`n"
    $databaseHeaderPattern = '-- Host: .*Database:\s*' + [regex]::Escape($sourceDatabase) + '\b'
    if ($headerText -notmatch $databaseHeaderPattern) {
        throw 'Dump header does not identify the approved source database; temporary output will be discarded.'
    }
    $versionMatch = [regex]::Match($headerText, '(?m)^-- Server version\s+([^\s]+)')
    if (-not $versionMatch.Success) { throw 'Could not read server version from dump header; temporary output will be discarded.' }
    $dumpServerVersionMatch = [regex]::Match($versionMatch.Groups[1].Value, '^(\d+\.\d+\.\d+)')
    if (-not $dumpServerVersionMatch.Success -or
        $dumpServerVersionMatch.Groups[1].Value -cne $expectedMySqlVersion) {
        throw "Dump server version is incompatible with local MySQL $expectedMySqlVersion; temporary output will be discarded."
    }

    $tableDefinitionPattern = '(?i)^\s*CREATE\s+TABLE\s+`(?<table>[A-Za-z0-9_]+)`\s*\('
    $tableDefinitionCounts = [System.Collections.Generic.Dictionary[string,int]]::new(
        [System.StringComparer]::OrdinalIgnoreCase
    )
    $tableDefinitionTotal = 0
    $tableDefinitionNames = [System.Collections.Generic.List[string]]::new()
    foreach ($line in [System.IO.File]::ReadLines($temporaryFullPath)) {
        if ($line -notmatch '(?i)^\s*CREATE\s+TABLE\b') { continue }
        $tableDefinitionMatch = [regex]::Match($line, $tableDefinitionPattern)
        if (-not $tableDefinitionMatch.Success) {
            throw 'Temporary dump contains an unsupported CREATE TABLE definition; output will be discarded.'
        }
        $tableName = $tableDefinitionMatch.Groups['table'].Value
        $tableDefinitionTotal = $tableDefinitionTotal + 1
        [void] $tableDefinitionNames.Add($tableName)
        if ($tableDefinitionCounts.ContainsKey($tableName)) {
            $tableDefinitionCounts[$tableName] = [int] $tableDefinitionCounts[$tableName] + 1
        } else {
            $tableDefinitionCounts[$tableName] = 1
        }
    }
    $actualTableNames = @($tableDefinitionCounts.Keys | Sort-Object -CaseSensitive)
    $missingTables = @(
        $expectedTables | Where-Object { $_ -notin $actualTableNames }
    )
    $expectedTablesFound = $expectedTables.Count - $missingTables.Count
    Write-Host "Expected table names found: $expectedTablesFound/$($expectedTables.Count)"
    Write-Host "Actual CREATE TABLE inventory: $($actualTableNames.Count) unique names; $tableDefinitionTotal definitions."

    $duplicateTableNames = @()
    foreach ($definitionGroup in $tableDefinitionCounts.GetEnumerator() | Where-Object { $_.Value -gt 1 }) {
        $originalNames = @(
            $tableDefinitionNames | Where-Object {
                [System.StringComparer]::OrdinalIgnoreCase.Equals($_, $definitionGroup.Key)
            }
        )
        $duplicateTableNames += ('{0} (x{1})' -f ($originalNames -join ', '), $definitionGroup.Value)
    }
    $unexpectedTables = @(
        $actualTableNames | Where-Object { $_ -notin $expectedTables }
    )
    $inventoryIssues = @()
    if ($missingTables.Count -gt 0) {
        $inventoryIssues += "missing: $($missingTables -join ', ')"
    }
    if ($duplicateTableNames.Count -gt 0) {
        $inventoryIssues += "duplicate: $($duplicateTableNames -join ', ')"
    }
    if ($unexpectedTables.Count -gt 0) {
        $inventoryIssues += "unexpected: $($unexpectedTables -join ', ')"
    }
    if ($actualTableNames.Count -ne $expectedTables.Count -and $inventoryIssues.Count -eq 0) {
        $inventoryIssues += "unique table count is $($actualTableNames.Count), expected $($expectedTables.Count)"
    }
    if ($inventoryIssues.Count -gt 0) {
        throw "Temporary dump table inventory mismatch ($($inventoryIssues -join '; ')); output will be discarded."
    }

    try {
        [System.IO.File]::Move($temporaryFullPath, $backupFullPath)
        $backupPublished = $true
    } catch [System.IO.IOException] {
        if (Test-Path -LiteralPath $backupFullPath) {
            throw 'A backup with this timestamp already exists; it was preserved and the new dump was discarded.'
        }
        throw 'Could not publish the validated backup; existing backups were preserved.'
    }
} finally {
    if ($null -ne $temporaryStream) {
        $temporaryStream.Dispose()
    }
    if (-not $backupPublished -and $temporaryFileCreated -and
        [System.IO.File]::Exists($temporaryFullPath)) {
        [System.IO.File]::Delete($temporaryFullPath)
    }
}

$fileInfo = Get-Item -LiteralPath $backupFullPath
Write-Host ''
Write-Host 'PRE-MIGRATION BACKUP FILE CHECKS PASSED' -ForegroundColor Green
Write-Host "File: $($fileInfo.FullName)"
Write-Host ("Size: {0:N2} MB" -f ($fileInfo.Length / 1MB))
Write-Host "Expected tables found: $expectedTablesFound/$($expectedTables.Count)"
Write-Host 'Routines, triggers, and events were requested.'
Write-Warning 'Table-definition checks do not prove data completeness or restorability. Run the separate restore-test script before migrations.'
