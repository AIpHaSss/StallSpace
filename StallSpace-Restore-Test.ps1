$ErrorActionPreference = 'Stop'

$mysqlExe = 'C:\laragon\bin\mysql\mysql-8.0.30-winx64\bin\mysql.exe'
if (-not (Test-Path -LiteralPath $mysqlExe -PathType Leaf)) {
    throw 'mysql client was not found; restore stopped.'
}

$expectedTables = @(
    'additional_rental_charges',
    'administrator',
    'audit_logs',
    'cache',
    'cache_locks',
    'failed_jobs',
    'installment_schedule',
    'installment_schedule_items',
    'job_batches',
    'jobs',
    'market_staff',
    'market_staff_blocks',
    'migrations',
    'notifications',
    'payment',
    'payment_receipt_sequence',
    'reservation',
    'reservation_request_stall',
    'reservation_requests',
    'reservation_stall',
    'stall',
    'super_admins',
    'system_settings',
    'vendor',
    'vendor_accounts',
    'vendor_activation_challenges',
    'vendor_approval_requests',
    'vendor_document',
    'vendor_self_registration_requests'
)

# Application writes should remain stopped through this comparison.
Write-Warning 'Keep application writes stopped during restore verification so source row counts remain comparable.'

$backupPath = Read-Host 'Enter the full path of the verified SQL backup'
if (-not (Test-Path -LiteralPath $backupPath -PathType Leaf)) {
    throw 'Backup file does not exist.'
}
if ((Get-Item -LiteralPath $backupPath).Length -le 0) {
    throw 'Backup file is empty.'
}

$backupFullPath = [System.IO.Path]::GetFullPath($backupPath)
$sourcePath = $backupFullPath.Replace('\', '/')

# mysql SOURCE path handling is constrained explicitly. Paths with spaces or
# unsupported characters are rejected before creating the test database.
if ($sourcePath -notmatch '^[A-Za-z0-9_:/.-]+$') {
    throw 'Unsupported backup path. Move the dump to a path containing only letters, digits, underscore, colon, slash, dot, or dash; spaces are not supported by this script.'
}

if (-not (Select-String -LiteralPath $backupFullPath -Pattern '^-- Host: .*Database:\s*stall_reservation_db\b' -Quiet)) {
    throw 'Backup header does not identify stall_reservation_db.'
}
if (Select-String -LiteralPath $backupFullPath -Pattern '^\s*USE\s+' -Quiet) {
    throw 'Dump contains a USE directive; refusing import to ensure the selected test database remains the target.'
}
if (Select-String -LiteralPath $backupFullPath -Pattern '^\s*CREATE\s+DATABASE\b' -Quiet) {
    throw 'Dump contains a CREATE DATABASE directive; refusing import.'
}
foreach ($tableName in $expectedTables) {
    $tablePattern = '^CREATE TABLE `' + [regex]::Escape($tableName) + '`'
    if (-not (Select-String -LiteralPath $backupFullPath -Pattern $tablePattern -Quiet)) {
        throw "Backup is missing the expected table definition for $tableName."
    }
}

# Read Laravel's active connection name without displaying credentials.
$connectionOutput = @(& php artisan tinker --execute="echo 'STALLSPACE_CONNECTION:' . config('database.default') . PHP_EOL;" 2>&1)
$connectionExitCode = $LASTEXITCODE
if ($connectionExitCode -ne 0) {
    throw 'Could not read the active Laravel connection.'
}
$connectionText = ($connectionOutput | ForEach-Object { [string] $_ }) -join "`n"
$connectionMatches = [regex]::Matches($connectionText, '(?m)^STALLSPACE_CONNECTION:([A-Za-z0-9_]+)\s*$')
if ($connectionMatches.Count -ne 1) {
    throw 'Laravel connection output was unexpected.'
}
$connectionName = $connectionMatches[0].Groups[1].Value

$configExpression = "echo 'STALLSPACE_CONFIG:' . json_encode(['host' => config('database.connections.$($connectionName).host'), 'port' => config('database.connections.$($connectionName).port'), 'database' => config('database.connections.$($connectionName).database'), 'username' => config('database.connections.$($connectionName).username'), 'charset' => DB::selectOne('SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [config('database.connections.$($connectionName).database')])->charset, 'collation' => DB::selectOne('SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [config('database.connections.$($connectionName).database')])->collation, 'server_version' => DB::selectOne('SELECT VERSION() AS version')->version]) . PHP_EOL;"
$configOutput = @(& php artisan tinker --execute=$configExpression 2>&1)
$configExitCode = $LASTEXITCODE
if ($configExitCode -ne 0) {
    throw 'Could not read Laravel settings or query the MySQL server.'
}
$configText = ($configOutput | ForEach-Object { [string] $_ }) -join "`n"
$configMatches = [regex]::Matches($configText, '(?m)^STALLSPACE_CONFIG:(\{[^\r\n]*\})\s*$')
if ($configMatches.Count -ne 1) {
    throw 'Laravel configuration output was unexpected.'
}
try {
    $dbConfig = $configMatches[0].Groups[1].Value | ConvertFrom-Json -ErrorAction Stop
} catch {
    throw 'Laravel configuration JSON was invalid.'
}

if ($dbConfig.database -ne 'stall_reservation_db') {
    throw 'Configured source database is not stall_reservation_db; restore stopped.'
}
if ([string]::IsNullOrWhiteSpace([string] $dbConfig.host) -or
    [string]::IsNullOrWhiteSpace([string] $dbConfig.port) -or
    [string]::IsNullOrWhiteSpace([string] $dbConfig.username)) {
    throw 'A required MySQL connection setting is missing.'
}
if ([string] $dbConfig.charset -notmatch '^[A-Za-z0-9_]+$') {
    throw 'Source database character set is invalid; restore stopped.'
}
if ([string] $dbConfig.collation -notmatch '^[A-Za-z0-9_]+$') {
    throw 'Source database collation is invalid; restore stopped.'
}

$restoreDatabase = 'stall_reservation_db_restore_test_' + (Get-Date -Format 'yyyyMMdd_HHmmss_fff')
if ($restoreDatabase -eq $dbConfig.database -or
    $restoreDatabase -notmatch '^stall_reservation_db_restore_test_[0-9]{8}_[0-9]{6}_[0-9]{3}$') {
    throw 'Generated restore-test database name failed safety validation.'
}

# Read-only collision check with the configured MySQL account. The generated
# database name has already passed the exact restore-test naming validation.
$collisionSql = "SELECT IF(COUNT(*) = 0, 'missing', 'exists') FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$restoreDatabase';"
$collisionOutput = @(& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    --batch `
    --skip-column-names `
    "--execute=$collisionSql" 2>&1)
$collisionExitCode = $LASTEXITCODE
if ($collisionExitCode -ne 0) {
    throw "Could not check for a restore-test database collision (mysql exit code $collisionExitCode)."
}
$collisionStatus = @($collisionOutput | ForEach-Object { ([string] $_).Trim() } | Where-Object { $_ -ne '' })
if ($collisionStatus.Count -ne 1 -or $collisionStatus[0] -notin @('missing', 'exists')) {
    throw 'MySQL returned an unexpected restore-test database collision status; refusing to continue.'
}
if ($collisionStatus[0] -ne 'missing') {
    throw 'Restore-test database already exists or its status was unexpected; refusing to overwrite it.'
}

# Use the source database's validated default character set and collation.
$createDatabaseSql = "CREATE DATABASE $restoreDatabase CHARACTER SET $($dbConfig.charset) COLLATE $($dbConfig.collation);"
& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    "--execute=$createDatabaseSql"

$createExitCode = $LASTEXITCODE
if ($createExitCode -ne 0) {
    throw 'Could not create the restore-test database.'
}

# The selected database is the uniquely named test database, never the source.
# The SQL file is read directly from disk; it is not loaded into PowerShell memory.
& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    "--database=$restoreDatabase" `
    "--execute=source $sourcePath"

$restoreExitCode = $LASTEXITCODE
if ($restoreExitCode -ne 0) {
    throw "Import failed. Test database retained for investigation: $restoreDatabase"
}

$tableListSql = "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$restoreDatabase' AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME;"
$restoredTableOutput = @(& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    --batch `
    --skip-column-names `
    "--execute=$tableListSql")

$tableListExitCode = $LASTEXITCODE
if ($tableListExitCode -ne 0) {
    throw "Could not verify restored tables. Test database retained: $restoreDatabase"
}
$restoredTableNames = @($restoredTableOutput | ForEach-Object { ([string] $_).Trim() } | Where-Object { $_ -ne '' })

$tableDifferences = @(Compare-Object `
    -ReferenceObject @($expectedTables | Sort-Object) `
    -DifferenceObject @($restoredTableNames | Sort-Object))
if ($tableDifferences.Count -gt 0) {
    $tableDifferences | Format-Table -AutoSize
    throw "Restored table names differ from the inspected source. Test database retained: $restoreDatabase"
}

# Query source row counts read-only from the exact configured source database.
# Build the query only from the inspected 29-table whitelist.
$identifierQuote = [string] [char] 96
$sourceDatabase = 'stall_reservation_db'
$sourceCountSelects = foreach ($tableName in $expectedTables) {
    $qualifiedTable = $identifierQuote + $sourceDatabase + $identifierQuote + '.' +
        $identifierQuote + $tableName + $identifierQuote
    "SELECT '$tableName' AS table_name, COUNT(*) AS row_count FROM $qualifiedTable"
}
$sourceCountSql = $sourceCountSelects -join ' UNION ALL '
$sourceCountOutput = @(& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    "--database=$sourceDatabase" `
    --batch `
    --skip-column-names `
    "--execute=$sourceCountSql" 2>&1)
$sourceCountExitCode = $LASTEXITCODE
if ($sourceCountExitCode -ne 0) {
    Write-Host "MySQL source row-count query failed with exit code $sourceCountExitCode. Database error output:"
    $sourceCountOutput | ForEach-Object { Write-Host ([string] $_) }
    throw "Could not read source row counts. Test database retained: $restoreDatabase"
}
$sourceCounts = @{}
foreach ($line in $sourceCountOutput) {
    $parts = ([string] $line) -split "`t"
    if ($parts.Length -ne 2 -or $parts[0] -notin $expectedTables) {
        throw "Source row-count output was unexpected. Test database retained: $restoreDatabase"
    }
    if ($sourceCounts.ContainsKey($parts[0])) {
        throw "Source row-count output duplicated $($parts[0]). Test database retained: $restoreDatabase"
    }
    $sourceRowCount = [int64] 0
    if (-not [int64]::TryParse($parts[1], [ref] $sourceRowCount)) {
        throw "Source row count for $($parts[0]) was invalid. Test database retained: $restoreDatabase"
    }
    $sourceCounts[$parts[0]] = $sourceRowCount
}
foreach ($tableName in $expectedTables) {
    if (-not $sourceCounts.ContainsKey($tableName)) {
        throw "Source row counts omitted $tableName. Test database retained: $restoreDatabase"
    }
}
if ($sourceCounts.Count -ne $expectedTables.Count) {
    throw "Source row-count result did not contain exactly $($expectedTables.Count) tables. Test database retained: $restoreDatabase"
}

# Build count SQL exclusively from the exact inspected table-name whitelist.
$countSelects = foreach ($tableName in $expectedTables) {
    $qualifiedTable = $identifierQuote + $restoreDatabase + $identifierQuote + '.' +
        $identifierQuote + $tableName + $identifierQuote
    "SELECT '$tableName' AS table_name, COUNT(*) AS row_count FROM $qualifiedTable"
}
$countSql = $countSelects -join ' UNION ALL '

$restoredCountOutput = @(& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    --batch `
    --skip-column-names `
    "--execute=$countSql")

$countQueryExitCode = $LASTEXITCODE
if ($countQueryExitCode -ne 0) {
    throw "Could not query restored row counts. Test database retained: $restoreDatabase"
}

$restoredCounts = @{}
foreach ($line in $restoredCountOutput) {
    $parts = ([string] $line) -split "`t"
    if ($parts.Length -eq 2) {
        $restoredCounts[$parts[0]] = [int64] $parts[1]
    }
}

$countComparison = foreach ($tableName in $expectedTables) {
    if (-not $restoredCounts.ContainsKey($tableName)) {
        throw "Restored row counts omitted $tableName. Test database retained: $restoreDatabase"
    }

    $sourceRows = [int64] $sourceCounts[$tableName]
    $restoredRows = [int64] $restoredCounts[$tableName]
    [pscustomobject] @{
        Table        = $tableName
        SourceRows   = $sourceRows
        RestoredRows = $restoredRows
        Match        = ($sourceRows -eq $restoredRows)
    }
}

$countComparison | Format-Table -AutoSize
$countMismatches = @($countComparison | Where-Object { -not $_.Match })
if ($countMismatches.Count -gt 0) {
    throw "One or more row counts differ. Test database retained: $restoreDatabase"
}

Write-Host "Restore test passed. Test database retained: $restoreDatabase"