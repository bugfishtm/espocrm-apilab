<?php

namespace Espo\Modules\ApiLab\Core;

use Espo\Core\InjectableFactory;
use Espo\ORM\EntityManager;

/**
 * Reads uploaded files back out of EspoCRM so that they can be sent as
 * multipart parts, as a raw binary body, or used as a client certificate.
 *
 * Storage is asked first through the file-storage manager, which is the only
 * route that also works for non-local storage back ends; the direct
 * data/upload path is the fallback for older installations.
 */
class AttachmentReader
{
    /** @var array<string, string> */
    private array $tempPathMap = [];

    public function __construct(
        private EntityManager $entityManager,
        private InjectableFactory $injectableFactory
    ) {}

    /**
     * @return array{contents: string, fileName: string, type: string}|null
     */
    public function read(?string $attachmentId): ?array
    {
        if (!$attachmentId) {
            return null;
        }

        $attachment = $this->entityManager->getEntityById('Attachment', $attachmentId);

        if (!$attachment) {
            return null;
        }

        $contents = $this->readContents($attachment, $attachmentId);

        if ($contents === null) {
            return null;
        }

        return [
            'contents' => $contents,
            'fileName' => (string) ($attachment->get('name') ?: $attachmentId),
            'type' => (string) ($attachment->get('type') ?: 'application/octet-stream'),
        ];
    }

    /**
     * Materialises an attachment on disk, because cURL needs a real path for
     * multipart parts and for TLS client certificates. Files are removed by
     * cleanUp() once the request is done.
     */
    public function toTempFile(?string $attachmentId, string $suffix = ''): ?string
    {
        if (!$attachmentId) {
            return null;
        }

        if (isset($this->tempPathMap[$attachmentId . $suffix])) {
            return $this->tempPathMap[$attachmentId . $suffix];
        }

        $file = $this->read($attachmentId);

        if ($file === null) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'espo-api-lab-');

        if ($path === false) {
            return null;
        }

        if (@file_put_contents($path, $file['contents']) === false) {
            @unlink($path);

            return null;
        }

        @chmod($path, 0600);

        $this->tempPathMap[$attachmentId . $suffix] = $path;

        return $path;
    }

    public function cleanUp(): void
    {
        foreach ($this->tempPathMap as $path) {
            @unlink($path);
        }

        $this->tempPathMap = [];
    }

    private function readContents(object $attachment, string $attachmentId): ?string
    {
        try {
            $manager = $this->injectableFactory->create(\Espo\Core\FileStorage\Manager::class);

            if (method_exists($manager, 'getContents')) {
                /** @phpstan-ignore-next-line */
                return (string) $manager->getContents($attachment);
            }
        }
        catch (\Throwable $e) {
            // Fall through to the direct path below.
        }

        $path = 'data/upload/' . $attachmentId;

        if (is_readable($path)) {
            $contents = @file_get_contents($path);

            if ($contents !== false) {
                return $contents;
            }
        }

        return null;
    }
}
