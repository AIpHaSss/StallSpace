$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'StallSpace-Restore-Path.psm1') -Force

$expectedMySqlVersion = '8.0.46'
$mysqlExeSetting = $env:STALLSPACE_MYSQL_EXE
if ([string]::IsNullOrWhiteSpace($mysqlExeSetting)) {
    $mysqlCommand = Get-Command 'mysql.exe' -CommandType Application -ErrorAction SilentlyContinue |
        Select-Object -First 1
    if ($null -eq $mysqlCommand) {
        throw 'mysql.exe was not found. Set STALLSPACE_MYSQL_EXE or add the required MySQL client to PATH.'
    }
    $mysqlExe = $mysqlCommand.Source
} else {
    $mysqlExe = [Environment]::ExpandEnvironmentVariables($mysqlExeSetting)
    if (-not (Test-Path -LiteralPath $mysqlExe -PathType Leaf)) {
        throw 'STALLSPACE_MYSQL_EXE does not identify an existing mysql.exe; restore test stopped.'
    }
}
if (-not (Test-Path -LiteralPath $mysqlExe -PathType Leaf)) {
    throw 'The discovered mysql.exe is unavailable; restore test stopped.'
}

$clientVersionOutput = @(& $mysqlExe --no-defaults --version 2>&1)
$clientVersionExitCode = $LASTEXITCODE
if ($clientVersionExitCode -ne 0) {
    throw 'Could not verify the mysql client version; restore test stopped.'
}
$clientVersionText = ($clientVersionOutput | ForEach-Object { [string] $_ }) -join ' '
$clientVersionMatch = [regex]::Match($clientVersionText, '(?i)\bVer\s+(\d+\.\d+\.\d+)\b')
if (-not $clientVersionMatch.Success -or
    $clientVersionMatch.Groups[1].Value -cne $expectedMySqlVersion) {
    throw "Incompatible mysql client version; MySQL $expectedMySqlVersion is required for restore verification."
}

$requiredTables = @(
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

if ([string]::IsNullOrWhiteSpace($env:LOCALAPPDATA)) {
    throw 'LOCALAPPDATA is not set; restore test stopped.'
}
$resolvedBackup = Resolve-StallSpaceRestoreBackupPath `
    -Path $backupPath `
    -LocalAppData $env:LOCALAPPDATA
$backupFullPath = $resolvedBackup.FullPath
$backupParentDirectory = [System.IO.Path]::GetDirectoryName($backupFullPath).TrimEnd('\')
if (-not (Test-Path -LiteralPath $backupParentDirectory -PathType Container)) {
    throw 'The selected backup directory does not exist.'
}
$sourceCommand = $resolvedBackup.SourceCommand

$backupReadLock = [System.IO.File]::Open(
    $backupFullPath,
    [System.IO.FileMode]::Open,
    [System.IO.FileAccess]::Read,
    [System.IO.FileShare]::Read
)
try {
    $pathToCheck = $backupFullPath
    while ($true) {
        $pathItem = Get-Item -LiteralPath $pathToCheck -Force
        if (($pathItem.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
            throw 'Backup path contains a symbolic link or reparse point; refusing ambiguous path resolution.'
        }

        $parentPath = [System.IO.Path]::GetDirectoryName($pathToCheck.TrimEnd('\'))
        if ([string]::IsNullOrWhiteSpace($parentPath) -or $parentPath -eq $pathToCheck) {
            break
        }
        $pathToCheck = $parentPath
    }

$headerLines = Get-Content -LiteralPath $backupFullPath -TotalCount 30
if (-not ($headerLines -match '^-- Host: .*Database:\s*stall_reservation_db\b')) {
    throw 'Backup header does not identify stall_reservation_db.'
}
$dumpVersionLine = $headerLines |
    Where-Object { $_ -match '^-- Server version\s+' } |
    Select-Object -First 1
$dumpVersionMatch = if ($null -ne $dumpVersionLine) {
    [regex]::Match([string] $dumpVersionLine, '^-- Server version\s+(\d+\.\d+\.\d+)')
} else {
    $null
}
if ($null -eq $dumpVersionMatch -or
    -not $dumpVersionMatch.Success -or
    $dumpVersionMatch.Groups[1].Value -cne $expectedMySqlVersion) {
    throw "Backup server version is incompatible; MySQL $expectedMySqlVersion is required."
}
if (Select-String -LiteralPath $backupFullPath -Pattern '^\s*DELIMITER\b' -Quiet) {
    throw 'Dump contains DELIMITER directives; refusing to inspect unsupported routine or trigger SQL.'
}
if (Select-String -LiteralPath $backupFullPath -Pattern '/\*(?!.*\*/)' -Quiet) {
    throw 'Dump contains a multi-line block comment; refusing ambiguous SQL inspection.'
}

function ConvertTo-InspectionSqlLine {
    param([string] $Line)

    $result = [System.Text.StringBuilder]::new()
    for ($index = 0; $index -lt $Line.Length; $index++) {
        $character = $Line[$index]

        if ($character -eq "'") {
            $literal = [System.Text.StringBuilder]::new()
            $closed = $false
            for ($literalIndex = $index + 1; $literalIndex -lt $Line.Length; $literalIndex++) {
                $literalCharacter = $Line[$literalIndex]
                if ($literalCharacter -eq '\') {
                    if ($literalIndex + 1 -ge $Line.Length) {
                        throw 'Dump contains an ambiguous SQL string escape; refusing import.'
                    }
                    [void] $literal.Append($literalCharacter)
                    $literalIndex++
                    [void] $literal.Append($Line[$literalIndex])
                    continue
                }
                if ($literalCharacter -eq "'" -and $literalIndex + 1 -lt $Line.Length -and $Line[$literalIndex + 1] -eq "'") {
                    [void] $literal.Append("'")
                    $literalIndex++
                    continue
                }
                if ($literalCharacter -eq "'") {
                    $index = $literalIndex
                    $closed = $true
                    break
                }
                [void] $literal.Append($literalCharacter)
            }
            if (-not $closed) {
                throw 'Dump contains a multi-line or unterminated SQL string; refusing import.'
            }
            if ($literal.ToString() -match '(?i)\b(?:ANSI_QUOTES|NO_BACKSLASH_ESCAPES)\b') {
                throw 'Dump uses an unsupported SQL quoting mode; refusing ambiguous inspection.'
            }
            [void] $result.Append('__SQL_LITERAL__')
            continue
        }

        if ($character -eq '"') {
            throw 'Dump contains double-quoted SQL; refusing ambiguous identifier and string parsing.'
        }

        if ($character -eq '`') {
            $identifier = [System.Text.StringBuilder]::new()
            $closed = $false
            for ($identifierIndex = $index + 1; $identifierIndex -lt $Line.Length; $identifierIndex++) {
                $identifierCharacter = $Line[$identifierIndex]
                if ($identifierCharacter -eq '`' -and $identifierIndex + 1 -lt $Line.Length -and $Line[$identifierIndex + 1] -eq '`') {
                    [void] $identifier.Append('`')
                    $identifierIndex++
                    continue
                }
                if ($identifierCharacter -eq '`') {
                    $index = $identifierIndex
                    $closed = $true
                    break
                }
                [void] $identifier.Append($identifierCharacter)
            }
            if (-not $closed -or $identifier.ToString() -notmatch '^[A-Za-z0-9_]+$') {
                throw 'Dump contains an unsupported or unterminated quoted identifier.'
            }
            [void] $result.Append('`').Append($identifier.ToString()).Append('`')
            continue
        }

        if ($character -eq '#' -or
            ($character -eq '-' -and $index + 1 -lt $Line.Length -and $Line[$index + 1] -eq '-' -and
                ($index + 2 -ge $Line.Length -or [char]::IsWhiteSpace($Line[$index + 2])))) {
            break
        }

        if ($character -eq '/' -and $index + 1 -lt $Line.Length -and $Line[$index + 1] -eq '*') {
            $commentEnd = $Line.IndexOf('*/', $index + 2, [System.StringComparison]::Ordinal)
            if ($commentEnd -lt 0) {
                throw 'Dump contains an unsupported multi-line SQL comment.'
            }
            if ($index + 2 -lt $Line.Length -and $Line[$index + 2] -eq '+') {
                throw 'Dump contains an unsupported executable SQL hint.'
            }
            if ($index + 2 -lt $Line.Length -and $Line[$index + 2] -eq '!') {
                $executableComment = $Line.Substring($index + 3, $commentEnd - ($index + 3))
                $executableComment = [regex]::Replace($executableComment, '^\s*\d{5,6}\s*', '')
                [void] $result.Append((ConvertTo-InspectionSqlLine -Line $executableComment))
            }
            $index = $commentEnd + 1
            continue
        }

        [void] $result.Append($character)
    }
    return $result.ToString()
}

function Assert-CanonicalDumpStatement {
    param([string] $Statement)

    $statementText = $Statement.Trim()
    if ([string]::IsNullOrWhiteSpace($statementText)) {
        return
    }
    $head = [regex]::Match($statementText, '^(?<first>[A-Za-z]+)(?:\s+(?<second>[A-Za-z]+))?')
    if (-not $head.Success) {
        throw 'Dump contains an unsupported SQL statement; refusing import.'
    }

    $first = $head.Groups['first'].Value.ToUpperInvariant()
    $second = $head.Groups['second'].Value.ToUpperInvariant()
    $allowed = (($first -eq 'CREATE' -and $second -eq 'TABLE') -or
        ($first -eq 'DROP' -and $second -eq 'TABLE') -or
        ($first -eq 'ALTER' -and $second -eq 'TABLE') -or
        ($first -eq 'INSERT' -and $second -eq 'INTO') -or
        ($first -eq 'LOCK' -and $second -eq 'TABLES') -or
        ($first -eq 'UNLOCK' -and $second -eq 'TABLES') -or
        ($first -eq 'START' -and $second -eq 'TRANSACTION') -or
        ($first -eq 'COMMIT' -and [string]::IsNullOrEmpty($second)) -or
        ($first -eq 'ROLLBACK' -and [string]::IsNullOrEmpty($second)))
    if ($first -eq 'SET') {
        $allowedSet = $statementText -match '(?i)^SET\s+(?:NAMES\b|TIME_ZONE\b|UNIQUE_CHECKS\b|FOREIGN_KEY_CHECKS\b|SQL_MODE\b|CHARACTER_SET_CLIENT\b|CHARACTER_SET_RESULTS\b|COLLATION_CONNECTION\b|SQL_NOTES\b|SESSION\s+TRANSACTION\s+ISOLATION\b|@@\s*SESSION\s*\.\s*SQL_LOG_BIN\b|@[A-Za-z_$][A-Za-z0-9_$]*)'
        if (-not $allowedSet -or
            $statementText -match '(?i)\b(?:GLOBAL|PERSIST|PERSIST_ONLY|PASSWORD|SELECT|CALL|DO|EXECUTE|PREPARE)\b' -or
            $statementText -match '[()]') {
            throw 'Dump contains an unsupported or unsafe SET statement.'
        }
        return
    }
    if ($first -eq 'INSERT' -and
        ($statementText -notmatch '(?i)^INSERT\s+INTO\s+(?:`[A-Za-z0-9_]+`|[A-Za-z0-9_$]+)\s+VALUES\b' -or
            $statementText -match '(?i)(?<![A-Za-z0-9_$])(?!VALUES\b)(?:`[A-Za-z0-9_]+`|[A-Za-z_$][A-Za-z0-9_$]*)\s*\(')) {
        throw 'Dump contains an unsupported or nonliteral INSERT statement.'
    }
    if (-not $allowed) {
        throw 'Dump contains an unsupported or database-changing SQL statement; refusing import.'
    }
}

function Remove-MySqlPasswordPrompt {
    param([object[]] $Output)

    foreach ($outputLine in $Output) {
        $sanitizedLine = ([string] $outputLine) -replace '(?i)Enter password:\s*', ''
        if (-not [string]::IsNullOrWhiteSpace($sanitizedLine)) {
            Write-Output $sanitizedLine
        }
    }
}

$statementPrefix = ''
$identifierTail = ''
$createTableDepth = 0
$inCreateTable = $false
$inCreateTableOptions = $false
$externalTableOptionPattern = '(?i)\b(?:DATA|INDEX)\s+DIRECTORY\b|\bTABLESPACE\b|\bCONNECTION\s*=|\bENGINE\s*=\s*FEDERATED\b'
$qualifiedIdentifierPattern = '(?:`[A-Za-z0-9_]+`|[A-Za-z0-9_$]+)\s*\.\s*(?:`[A-Za-z0-9_]+`|[A-Za-z0-9_$]+)'
foreach ($line in [System.IO.File]::ReadLines($backupFullPath)) {
    if ($line -match '^\s*\\') {
        throw 'Dump contains a MySQL client command; refusing import.'
    }
    $inspectionLine = ConvertTo-InspectionSqlLine -Line $line
    if ($inspectionLine -match '[^\x00-\x7F]') {
        throw 'Dump contains unsupported non-ASCII SQL syntax; refusing ambiguous inspection.'
    }
    $segments = [regex]::Split($inspectionLine, ';')
    for ($segmentIndex = 0; $segmentIndex -lt $segments.Length; $segmentIndex++) {
        $segment = $segments[$segmentIndex]
        if ($statementPrefix -match '^\s*CREATE\s+TABLE\b' -or
            ([string]::IsNullOrWhiteSpace($statementPrefix) -and $segment -match '^\s*CREATE\s+TABLE\b')) {
            $inCreateTable = $true
        }
        if ($inCreateTable) {
            $tableOptionText = [System.Text.StringBuilder]::new()
            for ($characterIndex = 0; $characterIndex -lt $segment.Length; $characterIndex++) {
                $character = $segment[$characterIndex]
                if ($inCreateTableOptions) {
                    [void] $tableOptionText.Append($character)
                    continue
                }
                if ($character -eq '(') {
                    $createTableDepth++
                } elseif ($character -eq ')') {
                    $createTableDepth--
                    if ($createTableDepth -eq 0) {
                        $inCreateTableOptions = $true
                    }
                }
            }
            if ($inCreateTableOptions -and $tableOptionText.ToString() -match $externalTableOptionPattern) {
                throw 'Dump contains an unsupported external-storage table option.'
            }
        }

        $isInsertStatement = $statementPrefix -match '^\s*INSERT\s+INTO\b' -or
            ([string]::IsNullOrWhiteSpace($statementPrefix) -and $segment -match '^\s*INSERT\s+INTO\b')
        if ($isInsertStatement -and
            ($segment -match '(?i)(?<![A-Za-z0-9_$])(?!VALUES\b)(?:`[A-Za-z0-9_]+`|[A-Za-z_$][A-Za-z0-9_$]*)\s*\(' -or
                $segment -match '(?i)\b(?:SELECT|CALL|DO|LOAD_FILE|SLEEP|BENCHMARK)\b')) {
            throw 'Dump contains a nonliteral or executable INSERT expression.'
        }
        $schemaScanText = $identifierTail + ' ' + $segment
        $schemaScanText = [regex]::Replace($schemaScanText, '(?i)@@\s*(?:SESSION|GLOBAL|LOCAL)\s*\.\s*[A-Za-z0-9_$]+', '__SYSTEM_VARIABLE__')
        $schemaScanText = [regex]::Replace($schemaScanText, '(?<![A-Za-z_$])\d+\.\d+(?:[eE][+-]?\d+)?(?![A-Za-z_$])', '__NUMBER__')
        if ($schemaScanText -match $qualifiedIdentifierPattern) {
            throw 'Dump contains a schema-qualified SQL reference; refusing import.'
        }
        if ($schemaScanText.Length -gt 128) {
            $identifierTail = $schemaScanText.Substring($schemaScanText.Length - 128)
        } else {
            $identifierTail = $schemaScanText
        }

        $prefixSegment = $segment.Trim()
        if (-not [string]::IsNullOrEmpty($prefixSegment)) {
            $prefixCandidate = if ([string]::IsNullOrEmpty($statementPrefix)) {
                $prefixSegment
            } else {
                $statementPrefix + ' ' + $prefixSegment
            }
            if ($prefixCandidate -match '^\s*SET\b' -and $prefixCandidate.Length -gt 2048) {
                throw 'Dump contains an overlong SET statement; refusing ambiguous inspection.'
            }
            if ($statementPrefix.Length -lt 2048) {
                $remainingLength = 2048 - $statementPrefix.Length
                if ([string]::IsNullOrEmpty($statementPrefix)) {
                    $statementPrefix = $prefixSegment.Substring(0, [Math]::Min($prefixSegment.Length, $remainingLength))
                } else {
                    $prefixSuffix = ' ' + $prefixSegment
                    $statementPrefix += $prefixSuffix.Substring(0, [Math]::Min($prefixSuffix.Length, $remainingLength))
                }
            }
        }
        if ($segmentIndex -lt $segments.Length - 1) {
            Assert-CanonicalDumpStatement -Statement $statementPrefix
            $statementPrefix = ''
            $identifierTail = ''
            $createTableDepth = 0
            $inCreateTable = $false
            $inCreateTableOptions = $false
        }
    }
}
Assert-CanonicalDumpStatement -Statement $statementPrefix

$dumpTableNames = [System.Collections.Generic.List[string]]::new()
$pendingTableName = $null
$tableStructurePattern = '^-- Table structure for table `(?<table>[A-Za-z0-9_]+)`\s*$'
$tableDefinitionPattern = '^\s*CREATE\s+TABLE\s+`(?<table>[A-Za-z0-9_]+)`\s*\('
foreach ($line in [System.IO.File]::ReadLines($backupFullPath)) {
    if ($line -match $tableStructurePattern) {
        if ($null -ne $pendingTableName) {
            throw "Backup table structure marker for $pendingTableName has no matching definition."
        }
        $pendingTableName = $Matches['table']
        continue
    }

    if ($line -match '^\s*CREATE\s+TABLE\b') {
        if ($null -eq $pendingTableName) {
            throw 'Dump contains CREATE TABLE outside a recognized mysqldump table section.'
        }
        if ($line -match '^\s*CREATE\s+TABLE\s+(?:`[^`]+`|[A-Za-z0-9_]+)\s*\.') {
            throw 'Dump contains a schema-qualified CREATE TABLE; refusing import.'
        }
        $tableDefinitionMatch = [regex]::Match($line, $tableDefinitionPattern)
        if (-not $tableDefinitionMatch.Success) {
            throw 'Dump contains an unsupported or ambiguous CREATE TABLE definition.'
        }
        if ($tableDefinitionMatch.Groups['table'].Value -cne $pendingTableName) {
            throw "Backup table structure marker for $pendingTableName does not match its table definition."
        }

        $dumpTableNames.Add($tableDefinitionMatch.Groups['table'].Value)
        $pendingTableName = $null
    }
}
if ($null -ne $pendingTableName) {
    throw "Backup table structure marker for $pendingTableName has no matching definition."
}
if ($dumpTableNames.Count -eq 0) {
    throw 'Backup contains no recognizable table definitions.'
}

$duplicateTableNames = @(
    $dumpTableNames |
        Group-Object |
        Where-Object { $_.Count -gt 1 } |
        ForEach-Object { $_.Name }
)
if ($duplicateTableNames.Count -gt 0) {
    throw 'Backup contains duplicate CREATE TABLE definitions; refusing import.'
}
$dumpTableNames = @($dumpTableNames | Sort-Object -CaseSensitive)

foreach ($tableName in $requiredTables) {
    if ($tableName -cnotin $dumpTableNames) {
        throw "Backup is missing the expected table definition for $tableName."
    }
}

$projectRootBase64 = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes($PSScriptRoot))
$configExpression = @'
$basePath = base64_decode('__PROJECT_ROOT_BASE64__', true);
ob_start();
try {
    if ($basePath === false) {
        throw new \RuntimeException('Configuration bootstrap failed.');
    }

    require $basePath . '/vendor/autoload.php';
    $app = new \Illuminate\Foundation\Application($basePath);

    $environmentLoader = new class extends \Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables {
        protected function writeErrorAndDie(\Dotenv\Exception\InvalidFileException $exception)
        {
            throw new \RuntimeException('Environment configuration could not be loaded.');
        }
    };
    $environmentLoader->bootstrap($app);
    (new \Illuminate\Foundation\Bootstrap\LoadConfiguration())->bootstrap($app);

    $configuration = $app->make('config');
    $connectionName = $configuration->get('database.default');
    if (!is_string($connectionName) || preg_match('/\A[A-Za-z0-9_]+\z/', $connectionName) !== 1) {
        throw new \RuntimeException('Database connection configuration is invalid.');
    }

    $connectionPrefix = 'database.connections.' . $connectionName . '.';
    $url = $configuration->get($connectionPrefix . 'url');
    $readUrl = $configuration->get($connectionPrefix . 'read.url');
    $writeUrl = $configuration->get($connectionPrefix . 'write.url');
    $configOutput = json_encode([
        'driver' => $configuration->get($connectionPrefix . 'driver'),
        'url_configured' => $url !== null && $url !== '',
        'host' => $configuration->get($connectionPrefix . 'host'),
        'read_host_configured' => $configuration->has($connectionPrefix . 'read.host'),
        'read_hosts' => $configuration->get($connectionPrefix . 'read.host'),
        'read_url_configured' => $readUrl !== null && $readUrl !== '',
        'write_host_configured' => $configuration->has($connectionPrefix . 'write.host'),
        'write_hosts' => $configuration->get($connectionPrefix . 'write.host'),
        'write_url_configured' => $writeUrl !== null && $writeUrl !== '',
        'port' => $configuration->get($connectionPrefix . 'port'),
        'username' => $configuration->get($connectionPrefix . 'username'),
    ], JSON_THROW_ON_ERROR);
} catch (\Throwable $exception) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    fwrite(STDERR, 'Could not load local MySQL connection configuration.');
    exit(1);
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

echo 'STALLSPACE_CONFIG:' . $configOutput . PHP_EOL;
'@
$configExpression = $configExpression.Replace('__PROJECT_ROOT_BASE64__', $projectRootBase64)
$configOutputLines = @(& php -r $configExpression 2>&1)
$configExitCode = $LASTEXITCODE
if ($configExitCode -ne 0) {
    throw 'Could not load local MySQL connection configuration.'
}
$configText = ($configOutputLines | ForEach-Object { [string] $_ }) -join "`n"
$configMatches = [regex]::Matches($configText, '(?m)^STALLSPACE_CONFIG:(\{[^\r\n]*\})\s*$')
if ($configMatches.Count -ne 1) {
    throw 'Local MySQL configuration output was unexpected.'
}
try {
    $dbConfig = $configMatches[0].Groups[1].Value | ConvertFrom-Json -ErrorAction Stop
} catch {
    throw 'Local MySQL configuration data was invalid.'
}

if ($dbConfig.driver -isnot [string] -or $dbConfig.driver -cne 'mysql' -or
    $dbConfig.url_configured -isnot [bool] -or $dbConfig.url_configured -or
    $dbConfig.read_url_configured -isnot [bool] -or $dbConfig.read_url_configured -or
    $dbConfig.write_url_configured -isnot [bool] -or $dbConfig.write_url_configured) {
    throw 'Only a direct MySQL connection without a connection URL is allowed.'
}
if ([string]::IsNullOrWhiteSpace([string] $dbConfig.host) -or
    [string]::IsNullOrWhiteSpace([string] $dbConfig.port) -or
    $dbConfig.username -isnot [string] -or [string]::IsNullOrWhiteSpace($dbConfig.username)) {
    throw 'A required MySQL connection setting is missing.'
}
if ([string] $dbConfig.port -notmatch '^[0-9]{1,5}$' -or
    [int] $dbConfig.port -lt 1 -or [int] $dbConfig.port -gt 65535) {
    throw 'Configured MySQL port is invalid.'
}
if ($dbConfig.host -isnot [string]) {
    throw 'MySQL primary host must be a single approved local hostname.'
}
$dbConfig.host = $dbConfig.host.Trim()
if ($dbConfig.host -notin @('127.0.0.1', 'localhost')) {
    throw 'MySQL primary host is not an explicitly approved local host.'
}
$hostSettings = @(
    [pscustomobject] @{ Name = 'primary'; Configured = $true; Value = $dbConfig.host },
    [pscustomobject] @{ Name = 'read'; Configured = [bool] $dbConfig.read_host_configured; Value = $dbConfig.read_hosts },
    [pscustomobject] @{ Name = 'write'; Configured = [bool] $dbConfig.write_host_configured; Value = $dbConfig.write_hosts }
)
foreach ($hostSetting in $hostSettings) {
    if (-not $hostSetting.Configured) {
        continue
    }
    $hostEntries = @($hostSetting.Value)
    if ($hostEntries.Count -eq 0) {
        throw "Configured MySQL $($hostSetting.Name) host is missing."
    }
    foreach ($hostEntry in $hostEntries) {
        if ($hostEntry -isnot [string]) {
            throw "Configured MySQL $($hostSetting.Name) host is invalid."
        }
        foreach ($hostCandidate in ($hostEntry -split ',')) {
            $candidate = $hostCandidate.Trim()
            if ([string]::IsNullOrWhiteSpace($candidate)) {
                throw "Configured MySQL $($hostSetting.Name) host is invalid."
            }
            if ($candidate -notin @('127.0.0.1', 'localhost')) {
                throw 'MySQL connection contains a host that is not explicitly approved as local.'
            }
        }
    }
}

$sourceDatabase = 'stall_reservation_db'
$metadataSql = "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME, VERSION() FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$sourceDatabase';"
$metadataOutput = @(& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    --batch `
    --skip-column-names `
    "--database=$sourceDatabase" `
    "--execute=$metadataSql" 2>&1)
$metadataExitCode = $LASTEXITCODE
if ($metadataExitCode -ne 0) {
    throw 'Could not query metadata from the approved local MySQL server.'
}
$metadataLines = @(Remove-MySqlPasswordPrompt -Output $metadataOutput | ForEach-Object { ([string] $_).Trim() } | Where-Object { $_ -ne '' })
if ($metadataLines.Count -ne 1) {
    throw 'Local MySQL metadata output was unexpected.'
}
$metadataParts = $metadataLines[0] -split "`t"
if ($metadataParts.Length -ne 3) {
    throw 'Local MySQL metadata row was unexpected.'
}
$dbMetadata = [pscustomobject] @{
    charset = $metadataParts[0]
    collation = $metadataParts[1]
    server_version = $metadataParts[2]
}

$serverVersionMatch = [regex]::Match(
    [string] $dbMetadata.server_version,
    '^(\d+\.\d+\.\d+)'
)
if (-not $serverVersionMatch.Success -or
    $serverVersionMatch.Groups[1].Value -cne $expectedMySqlVersion) {
    throw "Local MySQL server version is incompatible; MySQL $expectedMySqlVersion is required."
}
if ([string] $dbMetadata.charset -notmatch '^[A-Za-z0-9_]+$') {
    throw 'Source database character set is invalid; restore stopped.'
}
if ([string] $dbMetadata.collation -notmatch '^[A-Za-z0-9_]+$') {
    throw 'Source database collation is invalid; restore stopped.'
}

$protectedDatabases = @(
    'stall_reservation_db',
    'stallspace_recovery_staging',
    'stallspace_staff_test',
    'stallspace_recovery_restore_test_20261214'
)
$restoreDatabase = 'stallspace_restore_verification_20261214'
if ($restoreDatabase -cne 'stallspace_restore_verification_20261214' -or
    $restoreDatabase -in $protectedDatabases -or
    $restoreDatabase -ceq $sourceDatabase) {
    throw 'Fixed restore-test database name failed safety validation.'
}

# Read-only collision check with the configured MySQL account. The fixed
# database name has already passed the exact restore-test naming validation.
$collisionSql = "SELECT IF(COUNT(*) = 0, 'missing', 'exists') FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$restoreDatabase';"
Write-Host 'MySQL may request the password interactively for each operation; raw client output is suppressed.'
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
$collisionStatus = @(Remove-MySqlPasswordPrompt -Output $collisionOutput | ForEach-Object { ([string] $_).Trim() } | Where-Object { $_ -ne '' })
if ($collisionStatus.Count -ne 1 -or $collisionStatus[0] -notin @('missing', 'exists')) {
    throw 'MySQL returned an unexpected restore-test database collision status; refusing to continue.'
}
if ($collisionStatus[0] -ne 'missing') {
    throw 'Restore-test database already exists or its status was unexpected; refusing to overwrite it.'
}

# Use the approved source database's validated character set and collation.
$createDatabaseSql = "CREATE DATABASE $restoreDatabase CHARACTER SET $($dbMetadata.charset) COLLATE $($dbMetadata.collation);"
$createOutput = @(& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    "--execute=$createDatabaseSql" 2>&1)

$createExitCode = $LASTEXITCODE
if ($createExitCode -ne 0) {
    throw 'Could not create the restore-test database.'
}

# The selected database is the uniquely named test database, never the source.
# The SQL file is read directly from disk; it is not loaded into PowerShell memory.
# SOURCE consumes the rest of its command line as the filename, so quoting it would become part of the path.
$restoreOutput = @(& $mysqlExe `
    "--host=$($dbConfig.host)" `
    "--port=$($dbConfig.port)" `
    "--user=$($dbConfig.username)" `
    --password `
    "--database=$restoreDatabase" `
    "--execute=$sourceCommand" 2>&1)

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
    "--execute=$tableListSql" 2>&1)

$tableListExitCode = $LASTEXITCODE
if ($tableListExitCode -ne 0) {
    throw "Could not verify restored tables. Test database retained: $restoreDatabase"
}
$restoredTableLines = @(Remove-MySqlPasswordPrompt -Output $restoredTableOutput | ForEach-Object { ([string] $_).Trim() } | Where-Object { $_ -ne '' })
if (@($restoredTableLines | Where-Object { $_ -notmatch '^[A-Za-z0-9_]+$' }).Count -gt 0) {
    throw "MySQL returned an unexpected table-list result. Test database retained: $restoreDatabase"
}
$restoredTableNames = $restoredTableLines

$tableDifferences = @(Compare-Object `
    -ReferenceObject @($dumpTableNames) `
    -DifferenceObject @($restoredTableNames | Sort-Object -CaseSensitive) `
    -CaseSensitive)
if ($tableDifferences.Count -gt 0) {
    throw "Restored table names differ from the selected backup. Test database retained: $restoreDatabase"
}

# Query source row counts read-only from the explicit source database.
# Table names come only from validated CREATE TABLE definitions in the dump.
$identifierQuote = [string] [char] 96
$sourceCountSelects = foreach ($tableName in $dumpTableNames) {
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
    throw "Could not read source row counts (MySQL exit code $sourceCountExitCode). Test database retained: $restoreDatabase"
}
$sourceCountLines = @(Remove-MySqlPasswordPrompt -Output $sourceCountOutput)
$sourceCounts = @{}
foreach ($line in $sourceCountLines) {
    $parts = ([string] $line) -split "`t"
    if ($parts.Length -ne 2 -or $parts[0] -cnotin $dumpTableNames) {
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
foreach ($tableName in $dumpTableNames) {
    if (-not $sourceCounts.ContainsKey($tableName)) {
        throw "Source row counts omitted $tableName. Test database retained: $restoreDatabase"
    }
}
if ($sourceCounts.Count -ne $dumpTableNames.Count) {
    throw "Source row-count result did not contain exactly $($dumpTableNames.Count) tables. Test database retained: $restoreDatabase"
}

# Build count SQL exclusively from validated table names found in the dump.
$countSelects = foreach ($tableName in $dumpTableNames) {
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
    "--execute=$countSql" 2>&1)

$countQueryExitCode = $LASTEXITCODE
if ($countQueryExitCode -ne 0) {
    throw "Could not query restored row counts. Test database retained: $restoreDatabase"
}

$restoredCountLines = @(Remove-MySqlPasswordPrompt -Output $restoredCountOutput)
$restoredCounts = @{}
foreach ($line in $restoredCountLines) {
    $parts = ([string] $line) -split "`t"
    $restoredRowCount = [int64] 0
    if ($parts.Length -ne 2 -or $parts[0] -cnotin $dumpTableNames -or
        -not [int64]::TryParse($parts[1], [ref] $restoredRowCount) -or
        $restoredCounts.ContainsKey($parts[0])) {
        throw "Restored row-count output was unexpected. Test database retained: $restoreDatabase"
    }
    $restoredCounts[$parts[0]] = $restoredRowCount
}
if ($restoredCounts.Count -ne $dumpTableNames.Count) {
    throw "Restored row-count result did not contain exactly $($dumpTableNames.Count) tables. Test database retained: $restoreDatabase"
}

$countComparison = foreach ($tableName in $dumpTableNames) {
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
} finally {
    $backupReadLock.Dispose()
}