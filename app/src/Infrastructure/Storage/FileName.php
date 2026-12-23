<?php

namespace CampusDrive\Infrastructure\Storage;

/**
 * The name of a file as its author typed it. Only the content of an upload is checked: a file accepted as an
 * image could be named "exam.bat" and run by the student who downloads it. Its name therefore always ends
 * with the extension of its real type, which is the one of its stored name (see UploadService).
 */
final class FileName
{
    private const MAX_LENGTH = 255;
    /** Other spellings of an extension, kept as typed. */
    private const ALIASES = ['jpg' => ['jpeg']];
    /** Types a browser displays by itself; the others are downloaded. */
    private const DISPLAYED = ['pdf', 'jpg', 'png', 'gif', 'mp4', 'webm'];
    /** Control characters, and those that change the reading direction ("exam[U+202E]fdp.bat" reads "examtab.pdf"). */
    private const INVISIBLE = '/[\x00-\x1F\x7F\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** The name to record and display, with the extension of the stored file. */
    public static function withStoredExtension(string $name, string $storedName): string
    {
        $name = trim((string) preg_replace(self::INVISIBLE, '', mb_scrub($name, 'UTF-8')));
        $extension = self::extension($storedName);
        if ($extension === '') {
            return mb_substr($name, 0, self::MAX_LENGTH);
        }
        $typed = self::extension($name);
        $suffix = '.' . $extension;
        if ($typed === $extension || in_array($typed, self::ALIASES[$extension] ?? [], true)) {
            $suffix = mb_substr($name, -mb_strlen('.' . $typed));
            $name = mb_substr($name, 0, -mb_strlen($suffix));
        }
        return mb_substr($name === '' ? 'file' : $name, 0, self::MAX_LENGTH - mb_strlen($suffix)) . $suffix;
    }

    /** The Content-Disposition header: the name in full (RFC 5987), and in ASCII for old browsers. */
    public static function contentDisposition(string $name, string $storedName): string
    {
        // Characters that file systems refuse or read as a path.
        $name = (string) preg_replace('#[\\\\/:*?"<>|]#', '_', self::withStoredExtension($name, $storedName));
        $ascii = (string) preg_replace('/[^\x20-\x7E]|%/u', '_', $name);
        return (in_array(self::extension($storedName), self::DISPLAYED, true) ? 'inline' : 'attachment')
            . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }

    private static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }
}
