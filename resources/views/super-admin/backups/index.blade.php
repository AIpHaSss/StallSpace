@extends('super-admin.layouts.app')

@section('title', 'Backup Management')
@section('section', 'System oversight')
@section('heading', 'Backup Management')
@section('subheading', 'Create and manage private exports of the configured application database.')

@section('content')
    <style>
        .backup-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 7px; }
        .backup-actions form { display: inline; margin: 0; }
        .backup-notice { margin-top: 15px; padding: 12px 14px; border: 1px solid #d5dfd9; border-radius: 9px; color: #53645b; background: #f7faf8; font-size: 11px; }
        .backup-notice strong { color: #344a3f; }
        .backup-filename { overflow-wrap: anywhere; }
        @media (max-width: 620px) { .backup-actions { align-items: flex-start; flex-direction: column; } }
    </style>

    @if (session('success'))
        <div class="flash success" role="status">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="flash error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="overview-grid">
        <article class="overview-card">
            <span class="overview-label">Available backups</span>
            <strong>{{ number_format($summary['count']) }}</strong>
            <span class="overview-detail">Found in private backup storage</span>
        </article>
        <article class="overview-card">
            <span class="overview-label">Stored size</span>
            <strong>{{ number_format($summary['total_size'] / 1048576, 2) }} MB</strong>
            <span class="overview-detail">Combined size of listed backup files</span>
        </article>
        <article class="overview-card">
            <span class="overview-label">Latest backup</span>
            <strong>{{ $summary['latest']?->format('M j, Y') ?? 'Not created' }}</strong>
            <span class="overview-detail">{{ $summary['latest']?->format('g:i:s A') ?? 'No successful backup yet' }}</span>
        </article>
        <article class="overview-card">
            <span class="overview-label">Retention policy</span>
            <strong>Manual</strong>
            <span class="overview-detail">No automatic deletion or scheduled backups</span>
        </article>
    </div>

    <section class="section-block" aria-labelledby="create-backup-heading">
        <div class="panel">
            <div class="welcome">
                <div>
                    <h2 id="create-backup-heading">Create database backup</h2>
                    <p>Exports the currently configured MySQL or MariaDB database. The dump is streamed to private storage.</p>
                </div>
                <form method="POST" action="{{ route('super-admin.backups.store') }}" data-loading>
                    @csrf
                    <button class="button" type="submit" data-loading-label="Creating backup...">Create Backup</button>
                </form>
            </div>
            <div class="backup-notice">
                <strong>Storage:</strong> Private application storage, outside the public web directory.
                Backups are never removed automatically. Keep an additional copy in a separate secure location for disaster recovery.
                SHA-256 checksums help detect file changes but do not prove a backup can be restored.
            </div>
        </div>
    </section>

    <section class="section-block" aria-labelledby="backup-history-heading">
        <div class="section-heading">
            <div>
                <h2 id="backup-history-heading">Backup history</h2>
                <p>Only completed, non-empty backup files in the private backup directory are listed.</p>
            </div>
        </div>

        <div class="data-table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Backup file</th>
                        <th>Created</th>
                        <th>File size</th>
                        <th>SHA-256</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($backups as $backup)
                        <tr>
                            <td class="backup-filename"><strong>{{ $backup['filename'] }}</strong></td>
                            <td>{{ $backup['created_at']->format('M j, Y g:i:s A') }}</td>
                            <td>{{ number_format($backup['size'] / 1048576, 2) }} MB</td>
                            <td class="backup-filename">
                                @if ($backup['sha256'])
                                    <code>{{ $backup['sha256'] }}</code>
                                @else
                                    <span>Not available</span>
                                @endif
                            </td>
                            <td><span class="account-status active">{{ $backup['status'] }}</span></td>
                            <td>
                                <div class="backup-actions">
                                    <a class="button small secondary" href="{{ route('super-admin.backups.download', $backup['filename']) }}">Download</a>
                                    <form method="POST" action="{{ route('super-admin.backups.destroy', $backup['filename']) }}" onsubmit="return confirm('Permanently delete this backup? This cannot be undone.');">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="confirmed" value="1">
                                        <button class="button small danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td class="empty-state" colspan="6">No completed database backups are available yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
