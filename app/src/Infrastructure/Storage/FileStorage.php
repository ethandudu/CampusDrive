<?php

namespace CampusDrive\Infrastructure\Storage;

/**
 * Object storage used for uploaded files (S3-compatible: SeaweedFS in the default deployment).
 *
 * Implementations never load a whole file in memory, never expose the backend to the browser,
 * and translate every backend failure into a StorageException.
 * Keys come from ObjectKey::forFile(); implementations reject any other shape.
 */
interface FileStorage
{
    /**
     * Stores the local file under the key, replacing any existing object (large files use multipart upload).
     *
     * @throws StorageException
     */
    public function put(StorageArea $area, string $key, string $sourcePath, string $contentType): void;

    /**
     * Opens an object for reading, optionally a byte range (partial content for video playback).
     * The caller must close() the returned stream.
     *
     * @throws ObjectNotFoundException when the object does not exist
     * @throws StorageException
     */
    public function read(StorageArea $area, string $key, ?ByteRange $range = null): ObjectStream;

    /**
     * Copies an object to a local file (used by the worker before scanning). Existing file is overwritten;
     * a partial file is removed on failure.
     *
     * @throws ObjectNotFoundException when the object does not exist
     * @throws StorageException
     */
    public function downloadTo(StorageArea $area, string $key, string $destinationPath): void;

    /**
     * Returns the object's metadata, or null when it does not exist.
     *
     * @throws StorageException
     */
    public function stat(StorageArea $area, string $key): ?ObjectMetadata;

    /**
     * Deletes an object. Idempotent: deleting a missing object is not an error.
     *
     * @throws StorageException
     */
    public function delete(StorageArea $area, string $key): void;
}
