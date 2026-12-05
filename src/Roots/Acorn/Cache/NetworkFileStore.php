<?php

namespace Roots\Acorn\Cache;

use Illuminate\Cache\FileStore;
use RuntimeException;

class NetworkFileStore extends FileStore
{
    /**
     * Remove every site's items from the cache.
     *
     * @return bool
     */
    public function flush()
    {
        return $this->flushSites($this->directory);
    }

    /**
     * Remove every site's locks.
     *
     * @throws \RuntimeException
     */
    public function flushLocks(): bool
    {
        if (! $this->hasSeparateLockStore()) {
            throw new RuntimeException(
                'Flushing locks is only supported when the lock store is separate from the cache store.',
            );
        }

        return $this->flushSites($this->lockDirectory);
    }

    /**
     * Delete each site's `blog_{id}` directory.
     *
     * Other directories are left alone, and a directory that can't be deleted
     * doesn't stop the rest from being cleared.
     */
    protected function flushSites(string $directory): bool
    {
        if (! $this->files->isDirectory($directory)) {
            return false;
        }

        $successful = true;

        foreach ($this->files->directories($directory) as $site) {
            if (! preg_match('/^blog_\d+$/', basename($site))) {
                continue;
            }

            $this->files->deleteDirectory($site);

            if ($this->files->exists($site)) {
                $successful = false;
            }
        }

        return $successful;
    }
}
