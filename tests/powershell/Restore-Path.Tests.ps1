$ErrorActionPreference = 'Stop'

Import-Module (Join-Path $PSScriptRoot '..\..\StallSpace-Restore-Path.psm1') -Force

$localAppData = 'C:\Users\StallSpace Demo\AppData\Local'
$backupRoot = Join-Path $localAppData 'StallSpaceBackups'
$preMigrationDirectory = Join-Path $backupRoot 'PreMigration'

function Assert-Equal {
    param (
        [object] $Actual,
        [object] $Expected,
        [string] $Scenario
    )

    if ($Actual -cne $Expected) {
        throw "$Scenario failed: unexpected result."
    }
}

function Assert-Throws {
    param (
        [scriptblock] $Action,
        [string] $Scenario
    )

    try {
        $null = & $Action
    } catch {
        return
    }

    throw "$Scenario failed: expected the path to be rejected."
}

$rootBackup = Resolve-StallSpaceRestoreBackupPath `
    -Path (Join-Path $backupRoot 'weekly backup.sql') `
    -LocalAppData $localAppData
Assert-Equal $rootBackup.SourceCommand `
    'source C:/Users/StallSpace Demo/AppData/Local/StallSpaceBackups/weekly backup.sql' `
    'Spaces in the approved root backup path'

$preMigrationBackup = Resolve-StallSpaceRestoreBackupPath `
    -Path (Join-Path $preMigrationDirectory 'pre migration backup.sql') `
    -LocalAppData $localAppData
Assert-Equal $preMigrationBackup.SourceCommand `
    'source C:/Users/StallSpace Demo/AppData/Local/StallSpaceBackups/PreMigration/pre migration backup.sql' `
    'Spaces in the approved pre-migration backup path'

Assert-Throws {
    Resolve-StallSpaceRestoreBackupPath `
        -Path (Join-Path $backupRoot 'nested\backup.sql') `
        -LocalAppData $localAppData
} 'Nested backup directory'

Assert-Throws {
    Resolve-StallSpaceRestoreBackupPath `
        -Path (Join-Path $localAppData 'backup.sql') `
        -LocalAppData $localAppData
} 'Path outside approved directories'

Assert-Throws {
    Resolve-StallSpaceRestoreBackupPath `
        -Path (Join-Path $preMigrationDirectory '..\backup.sql') `
        -LocalAppData $localAppData
} 'Parent-directory traversal'

Assert-Throws {
    Resolve-StallSpaceRestoreBackupPath `
        -Path (Join-Path $backupRoot 'backup.txt') `
        -LocalAppData $localAppData
} 'Non-SQL extension'

Assert-Throws {
    Resolve-StallSpaceRestoreBackupPath `
        -Path (Join-Path $backupRoot 'backup;source.sql') `
        -LocalAppData $localAppData
} 'MySQL command delimiter in filename'

Write-Output 'Restore path tests passed.'
