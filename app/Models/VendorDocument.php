<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class VendorDocument extends Model
{
    protected $table = 'vendor_document';

    protected $primaryKey = 'document_id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'submission_date' => 'date',
        'verified_at' => 'datetime',
    ];

    public function getRouteKeyName(): string
    {
        return 'document_id';
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'vendor_id');
    }

    public function hasValidStoredFile(): bool
    {
        return is_string($this->file_path)
            && trim($this->file_path) !== ''
            && Storage::disk('local')->exists($this->file_path);
    }
}
