<?php

namespace App\Services;


use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// @legacy
class FileStorageService
{
    /**
     * Summary of storeFile
     * @param \Illuminate\Http\UploadedFile $file
     * @param string $path The folder where the file will be stored
     * @param string $disk The place where the file will be stored
     * @return string Path to the file
     * 
     */
    public function storeFile(UploadedFile $file, string $path, string $disk = "local"): string
    {
        return $file->store($path, $disk);
    }

    public function deleteFile(string $path, string $disk = "local"): bool
    {
        return Storage::disk($disk)->delete($path);
    }
}