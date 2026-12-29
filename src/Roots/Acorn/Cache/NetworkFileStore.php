<?php

namespace Roots\Acorn\Cache;

use Illuminate\Cache\FileStore;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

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
     * Empty each site's `blog_{id}` directory.
     *
     * The directories are kept, since flushing a single site fails without
     * one. Other directories are left alone, and a directory that can't be
     * emptied doesn't stop the rest from being cleared.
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

            try {
                $this->files->cleanDirectory($site);

                $successful = $this->files->isEmptyDirectory($site) && $successful;
            } catch (InvalidArgumentException|UnexpectedValueException) {
                $successful = false;
            }
        }

        return $successful;
    }
}
