<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Keeps the packed list, its metadata and the refused counter in var/vetter/.
 *
 * The packed list is a plain binary file read once per request, and only when a
 * request needs checking. Files are written to a temp name and renamed into place.
 * Nothing here is reachable from the web: var/ is outside the web root (pub/), and
 * Magento's own var/.htaccess denies it on stores whose web root is the Magento root.
 * Nothing is written to the database per request.
 */
class Storage
{
    public const DIR = 'vetter';
    private const LIST_FILE = 'vetter/list.bin';
    private const META_FILE = 'vetter/meta.json';
    private const COUNTER_FILE = 'vetter/refused.json';
    private const LAZY_FILE = 'vetter/lazy.stamp';
    private const COUNTER_MAX = 256;

    /**
     * @var Filesystem
     */
    private $filesystem;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var WriteInterface|null
     */
    private $dir;

    /**
     * @var string|null
     */
    private $packed;

    /**
     * @var array|null
     */
    private $meta;

    /**
     * @param Filesystem $filesystem
     * @param Json $json
     */
    public function __construct(Filesystem $filesystem, Json $json)
    {
        $this->filesystem = $filesystem;
        $this->json = $json;
    }

    /**
     * Packed list ('' when none).
     *
     * @return string
     */
    public function getPacked(): string
    {
        if ($this->packed === null) {
            $this->packed = $this->read(self::LIST_FILE);
            if (strlen($this->packed) % VetterList::RECORD !== 0) {
                $this->packed = '';
            }
        }
        return $this->packed;
    }

    /**
     * Metadata of the stored list.
     *
     * Keys: url, entries, ranges, generated, etag, last_modified, fetched_at, checked_at, last_error, error_at.
     *
     * @return array
     */
    public function getMeta(): array
    {
        if ($this->meta === null) {
            $this->meta = $this->decode($this->read(self::META_FILE));
        }
        return $this->meta;
    }

    /**
     * Unix time of the last successful download or 304 check (0 when never).
     *
     * @return int
     */
    public function getLastGoodCheck(): int
    {
        $meta = $this->getMeta();
        return max((int) ($meta['fetched_at'] ?? 0), (int) ($meta['checked_at'] ?? 0));
    }

    /**
     * Save a new list and its metadata.
     *
     * @param string $packed
     * @param array $meta
     * @return void
     */
    public function saveList(string $packed, array $meta): void
    {
        $this->write(self::LIST_FILE, $packed);
        $this->saveMeta($meta);
        $this->packed = $packed;
    }

    /**
     * Save metadata only.
     *
     * @param array $meta
     * @return void
     */
    public function saveMeta(array $meta): void
    {
        $this->write(self::META_FILE, $this->json->serialize($meta));
        $this->meta = $meta;
    }

    /**
     * Counter of refused requests: ['count' => int, 'since' => int].
     *
     * Read under a shared lock, so a write in progress is never seen half done.
     *
     * @return array
     */
    public function getCounter(): array
    {
        $data = [];
        try {
            $dir = $this->getDir();
            if ($dir->isFile(self::COUNTER_FILE)) {
                $file = $dir->openFile(self::COUNTER_FILE, 'r');
                $file->lock(LOCK_SH);
                $data = $this->decode((string) $file->read(self::COUNTER_MAX));
                $file->unlock();
                $file->close();
            }
        } catch (\Exception $e) {
            $data = [];
        }
        return ['count' => (int) ($data['count'] ?? 0), 'since' => (int) ($data['since'] ?? 0)];
    }

    /**
     * Add one to the refused counter: no database, one small file of fixed size.
     *
     * The read-add-write runs under an exclusive lock on the counter file, so concurrent
     * refused requests are counted exactly. The file holds one short JSON object (under
     * 64 bytes), rewritten in place, so it cannot grow.
     *
     * @return void
     */
    public function incrementCounter(): void
    {
        try {
            $dir = $this->getDir();
            $this->ensureDir($dir);
            $file = $dir->openFile(self::COUNTER_FILE, 'c+');
            $file->lock(LOCK_EX);
            $data = $this->decode((string) $file->read(self::COUNTER_MAX));
            $data = [
                'count' => (int) ($data['count'] ?? 0) + 1,
                'since' => (int) ($data['since'] ?? 0) ?: time(),
            ];
            $file->seek(0);
            // Padded: the count only grows, so each write covers the previous one completely.
            $file->write(str_pad($this->json->serialize($data), 64));
            $file->flush();
            $file->unlock();
            $file->close();
        } catch (\Exception $e) {
            return; // counting is best effort and must never break the 403
        }
    }

    /**
     * Claim the lazy-refresh slot: true at most once per $interval seconds, across all PHP processes.
     *
     * The attempt time is written (under an exclusive, non-blocking lock) before the refresh
     * starts, so a broken cron cannot start repeated downloads.
     *
     * @param int $interval
     * @return bool
     */
    public function claimLazySlot(int $interval): bool
    {
        try {
            $dir = $this->getDir();
            $this->ensureDir($dir);
            $file = $dir->openFile(self::LAZY_FILE, 'c+');
        } catch (\Exception $e) {
            return false;
        }
        $claimed = false;
        try {
            $file->lock(LOCK_EX | LOCK_NB); // another request holds it: it is claiming right now
            $last = (int) trim((string) $file->read(32));
            if (time() - $last >= $interval) {
                $file->seek(0);
                $file->write(str_pad((string) time(), 20));
                $file->flush();
                $claimed = true;
            }
            $file->unlock();
        } catch (\Exception $e) {
            $claimed = false;
        }
        try {
            $file->close();
        } catch (\Exception $e) {
            return $claimed;
        }
        return $claimed;
    }

    /**
     * Delete var/vetter and everything in it.
     *
     * @return void
     */
    public function deleteAll(): void
    {
        $dir = $this->getDir();
        if ($dir->isExist(self::DIR)) {
            $dir->delete(self::DIR);
        }
        $this->packed = null;
        $this->meta = null;
    }

    /**
     * Read a file under var/, '' when missing.
     *
     * @param string $path
     * @return string
     */
    private function read(string $path): string
    {
        try {
            $dir = $this->getDir();
            return $dir->isFile($path) ? (string) $dir->readFile($path) : '';
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Write a file under var/ atomically (temp file, then rename).
     *
     * @param string $path
     * @param string $data
     * @return void
     */
    private function write(string $path, string $data): void
    {
        $dir = $this->getDir();
        $this->ensureDir($dir);
        $tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $dir->writeFile($tmp, $data);
        $dir->renameFile($tmp, $path);
    }

    /**
     * Create var/vetter/.
     *
     * @param WriteInterface $dir
     * @return void
     */
    private function ensureDir(WriteInterface $dir): void
    {
        if (!$dir->isDirectory(self::DIR)) {
            $dir->create(self::DIR);
        }
    }

    /**
     * Decode JSON to an array, [] on anything else.
     *
     * @param string $data
     * @return array
     */
    private function decode(string $data): array
    {
        $data = trim($data);
        if ($data === '') {
            return [];
        }
        try {
            $value = $this->json->unserialize($data);
        } catch (\InvalidArgumentException $e) {
            return [];
        }
        return is_array($value) ? $value : [];
    }

    /**
     * Writable var/ directory.
     *
     * @return WriteInterface
     */
    private function getDir(): WriteInterface
    {
        if ($this->dir === null) {
            $this->dir = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        }
        return $this->dir;
    }
}
