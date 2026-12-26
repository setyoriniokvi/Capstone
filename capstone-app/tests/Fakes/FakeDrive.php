<?php

namespace Tests\Fakes;

use App\Services\Drive\DriveGateway;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** Drive palsu untuk test sinkronisasi. */
class FakeDrive implements DriveGateway
{
    public array $calls = [];

    public bool $fail = false;

    public bool $failShare = false;

    private int $seq = 0;

    private function guard(): void
    {
        if ($this->fail) {
            throw new RuntimeException('Drive tidak tersedia');
        }
    }

    public function createFolder(string $name, ?string $parentId): string
    {
        $this->guard();

        return 'folder-'.md5($name);
    }

    public function upload(string $folderId, string $name, string $mime, string $localPath): string
    {
        $this->guard();
        $this->calls[] = ['create', $name];

        return 'file-'.++$this->seq;
    }

    public function update(string $fileId, string $name, string $mime, string $localPath): string
    {
        $this->guard();
        $this->calls[] = ['update', $fileId];

        return $fileId;
    }

    public function trash(string $fileId): void
    {
        $this->guard();
        $this->calls[] = ['trash', $fileId];
    }

    public function delete(string $fileId): void
    {
        $this->guard();
        $this->calls[] = ['delete', $fileId];
    }

    public function shareWith(string $fileId, string $email): void
    {
        $this->guard();
        if ($this->failShare) {
            throw new RuntimeException('Email bukan akun Google');
        }
        $this->calls[] = ['share', $email];
    }

    public function download(string $fileId): StreamInterface
    {
        $this->guard();
        $this->calls[] = ['download', $fileId];

        return Utils::streamFor("isi-drive-{$fileId}");
    }
}
