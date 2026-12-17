function Resolve-StallSpaceRestoreBackupPath {
    [CmdletBinding()]
    param (
        [Parameter(Mandatory = $true)]
        [string] $Path,

        [Parameter(Mandatory = $true)]
        [string] $LocalAppData
    )

    if ([string]::IsNullOrWhiteSpace($Path) -or
        [string]::IsNullOrWhiteSpace($LocalAppData) -or
        -not [System.IO.Path]::IsPathRooted($Path)) {
        throw 'A fully qualified backup path and LOCALAPPDATA directory are required.'
    }

    $pathSegments = $Path.Replace('\', '/').Split('/')
    if ($pathSegments -contains '..') {
        throw 'Backup paths containing parent-directory traversal are not allowed.'
    }

    $fullPath = [System.IO.Path]::GetFullPath($Path)
    if ([System.IO.Path]::GetExtension($fullPath) -ine '.sql') {
        throw 'Selected backup must be an SQL file.'
    }

    $approvedBackupRoot = [System.IO.Path]::GetFullPath(
        (Join-Path $LocalAppData 'StallSpaceBackups')
    ).TrimEnd('\')
    $approvedBackupDirectories = @(
        $approvedBackupRoot,
        [System.IO.Path]::GetFullPath(
            (Join-Path $approvedBackupRoot 'PreMigration')
        ).TrimEnd('\')
    )
    $backupParentDirectory = [System.IO.Path]::GetDirectoryName($fullPath).TrimEnd('\')
    $backupDirectoryApproved = @(
        $approvedBackupDirectories | Where-Object {
            [string]::Equals(
                $_,
                $backupParentDirectory,
                [System.StringComparison]::OrdinalIgnoreCase
            )
        }
    ).Count -gt 0
    if (-not $backupDirectoryApproved) {
        throw 'Selected backup must be directly inside %LOCALAPPDATA%\StallSpaceBackups or its PreMigration folder.'
    }

    $sourcePath = $fullPath.Replace('\', '/')
    if ($sourcePath -notmatch '^[A-Za-z0-9_:/ .-]+$' -or
        $sourcePath -cne $sourcePath.Trim()) {
        throw 'Backup path contains characters unsupported by the MySQL SOURCE command.'
    }

    [pscustomobject] @{
        FullPath = $fullPath
        SourcePath = $sourcePath
        SourceCommand = "source $sourcePath"
    }
}

Export-ModuleMember -Function Resolve-StallSpaceRestoreBackupPath
