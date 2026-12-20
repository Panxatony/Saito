<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace ImageUploader\Lib;

use Cake\Utility\Text;

/**
 * Configuration class for the uploader
 */
class UploaderConfig
{
    /** @var string key used for CakePHP upload cache */
    private const CACHE_KEY = 'uploadsThumbnails';

    /** @var int max upload size in bytes */
    private $defaultSize = 2000000;

    /** @var int max number of allowed uploads per user */
    private $maxNumberOfUploads = 10;

    /** @var int|null max bytes all uploads of one user may take; null: no limit */
    private $maxBytesPerUser = null;

    /** @var array allowed mime types */
    private $types = [];

    /** @var int Threshold (and rough target) for resizing images in bytes */
    private $defaultResize = 650000;

    /** @var int Jpeg compression factor between 0 and 100 */
    private $jpegCompression = 92;

    /**
     * Max allowed image resolution in pixels (width * height).
     * Guards image decoding (GD/SimpleImage) against decompression bombs:
     * a small, highly-compressible file can otherwise declare enormous
     * dimensions and exhaust memory when rasterized. 40 MP covers ordinary
     * camera/phone photos while rejecting absurd sizes.
     */
    private int $maxImagePixels = 40000000;

    /**
     * Set image compression quality
     *
     * @param int $quality Integer between 0 and 100
     * @throws \InvalidArgumentException if quality isn't valid.
     * @return self
     */
    public function setImageCompressionQuality(int $quality): self
    {
        if ($quality < 0 || $quality > 100) {
            throw new \InvalidArgumentException(
                "Image compression quality must be between 0 and 100.",
                1596204082
            );
        }
        $this->setJpegCompressionFactor($quality);

        return $this;
    }

    /**
     * Set JPEG compression quality
     *
     * @param int $compression Number between 0 and 100
     * @return self
     * @throws \InvalidArgumentException if compression factor isn't valid.
     */
    protected function setJpegCompressionFactor(int $compression): self
    {
        if ($compression < 0 || $compression > 100) {
            throw new \InvalidArgumentException(
                "Jpeg compression factor must be between 0 and 100.",
                1596187723
            );
        }
        $this->jpegCompression = $compression;

        return $this;
    }

    /**
     * Get Jpeg compression factor
     *
     * @return int
     */
    public function getJpegCompressionFactor(): int
    {
        return $this->jpegCompression;
    }

    /**
     * Set default max file size when resizing a type
     *
     * @param string|int $size Size in bytes as int or string e.g. "3MB"
     * @return self
     * @throws \InvalidArgumentException if size isn't valid.
     */
    public function setDefaultMaxResize($size): self
    {
        if (is_string($size)) {
            $size = self::parseSize($size, 'Default max resize', 1596199482);
        }
        if (!is_int($size)) {
            throw new \InvalidArgumentException(
                'Default max resize isn\'t a number.',
                1596199482
            );
        }
        $this->defaultResize = $size;

        return $this;
    }

    /**
     * Get max file size when resizing a type
     *
     * @return int Size in bytes
     */
    public function getMaxResize(): int
    {
        return $this->defaultResize;
    }

    /**
     * Set max allowed image resolution (width * height) in pixels.
     *
     * @param int $pixels Max number of pixels; must be positive.
     * @return self
     * @throws \InvalidArgumentException if the value isn't positive.
     */
    public function setMaxImagePixels(int $pixels): self
    {
        if ($pixels < 1) {
            throw new \InvalidArgumentException(
                'Max image pixels must be a positive number.',
                1719910000,
            );
        }
        $this->maxImagePixels = $pixels;

        return $this;
    }

    /**
     * Get max allowed image resolution (width * height) in pixels.
     *
     * @return int max pixels
     */
    public function getMaxImagePixels(): int
    {
        return $this->maxImagePixels;
    }

    /**
     * Sets max allowed uploads per user
     *
     * @param int $max Max uploads
     * @return self
     */
    public function setMaxNumberOfUploadsPerUser(int $max): self
    {
        $this->maxNumberOfUploads = $max;

        return $this;
    }

    /**
     * Gets max allowed uploads per user
     *
     * @return int max uploads per user
     */
    public function getMaxNumberOfUploadsPerUser(): int
    {
        return $this->maxNumberOfUploads;
    }

    /**
     * Sets how much space the uploads of one user may take together.
     *
     * The number of uploads alone says little: 5000 files of 8 MB are 40 GB
     * for a single account. Off unless set — an installation that never had
     * the limit must not start refusing uploads on an update.
     *
     * A member below the limit may still upload, so the total can end up one
     * file above it; what is counted is what the files take after resizing.
     *
     * @param string|int|null $number bytes as int or string e.g. "500MB"; null for no limit
     * @return self
     */
    public function setMaxBytesPerUser(string|int|null $number): self
    {
        if (is_string($number)) {
            $number = self::parseSize($number, 'Max upload space per user', 1766188800);
        }
        if ($number !== null && $number < 1) {
            throw new \InvalidArgumentException(
                'Max upload space per user isn\'t a positive number.',
                1766188800
            );
        }

        $this->maxBytesPerUser = $number;

        return $this;
    }

    /**
     * Gets how much space the uploads of one user may take together.
     *
     * @return int|null bytes, or null for no limit
     */
    public function getMaxBytesPerUser(): ?int
    {
        return $this->maxBytesPerUser;
    }

    /**
     * Set default max file size
     *
     * @param string|int $number bytes as int or string e.g. "3MB"
     * @return self
     */
    public function setDefaultMaxFileSize($number): self
    {
        if (is_string($number)) {
            $number = self::parseSize($number, 'Max upload size', 1561364890);
        }
        if (!is_int($number)) {
            throw new \InvalidArgumentException(
                'Max upload size isn\'t a number.',
                1561364890
            );
        }

        $this->defaultSize = $number;

        return $this;
    }

    /**
     * Adds a new mime type which is allowed to be uploaded
     *
     * @param string $type mime type as in "image/jpeg"
     * @param string|int|null $size optional file size different from default file size
     * @return self
     */
    public function addType(string $type, $size = null): self
    {
        if ($size === null) {
            $size = $this->defaultSize;
        } elseif (is_string($size)) {
            $size = self::parseSize($size, 'Upload size', 1561364891);
        }
        if (!is_int($size)) {
            throw new \InvalidArgumentException(
                'Upload size isn\'t a number.',
                1561364891
            );
        }
        $this->types[$type] = ['size' => $size ?: $this->defaultSize];

        return $this;
    }

    /**
     * Gets all allowed file types as array
     *
     * @return array file types
     */
    public function getAllTypes(): array
    {
        return array_keys($this->types);
    }

    /**
     * Gets file size for a a mime type
     *
     * @param string $type mime-type
     * @return int file-size in bytes
     * @throws \RuntimeException if mime-type isn't set
     */
    public function getSize(string $type): int
    {
        if (!$this->hasType($type)) {
            throw new \RuntimeException(
                sprintf('Upload type %s not found.', $type),
                1561357996
            );
        }

        return $this->types[$type]['size'];
    }

    /**
     * Gets cache key
     *
     * @return string cache-key
     */
    public function getCacheKey(): string
    {
        return self::CACHE_KEY;
    }

    /**
     * Checks if a mime-type is registered
     *
     * @param string $type mime-type
     * @return bool is type registered
     */
    public function hasType(string $type): bool
    {
        return !empty($this->types[$type]);
    }

    /**
     * Turn a size written as text ("8MB") into bytes, or say so when it is not one.
     *
     * `Text::parseFileSize()` takes a fallback and returns it instead of
     * complaining when it cannot read the value — so `'8 Megabytes'` in
     * `config/saito_config.php` quietly became the built-in default and the
     * `is_int()` checks below never saw anything wrong. An operator who mistypes
     * an upload limit should hear about it, not silently get 2 MB.
     *
     * @param string $size size as text, e.g. "8MB"
     * @param string $what what is being configured, for the message
     * @param int $code error code of the caller
     * @return int size in bytes
     * @throws \InvalidArgumentException if the value cannot be read
     */
    private static function parseSize(string $size, string $what, int $code): int
    {
        try {
            // `false` as the fallback makes it throw rather than substitute.
            return (int)Text::parseFileSize($size, false);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException(
                sprintf('%s "%s" is not a readable size.', $what, $size),
                $code,
                $e
            );
        }
    }
}
