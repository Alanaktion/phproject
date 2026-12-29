<?php

namespace Helper;

class File extends \Image
{
    public static $mimeMap = [
        "image" => [
            "image/jpeg",
            "image/png",
            "image/gif",
            "image/bmp",
        ],
        "icon" => [
            "audio/.+" => "_audio",
            "application/.*zip" => "_archive",
            "application/x-php" => "_code",
            "(application|text)/xml" => "_code",
            "text/html" => "_code",
            "image/.+" => "_image",
            "application/x-photoshop" => "_image",
            "video/.+" => "_video",
            "application/.*pdf" => "pdf",
            "text/[ct]sv" => "csv",
            "text/.+-separated-values" => "csv",
            "text/.+" => "txt",
            "application/sql" => "txt",
            "application/vnd\.oasis\.opendocument\.graphics" => "odg",
            "application/vnd\.oasis\.opendocument\.spreadsheet" => "ods",
            "application/vnd\.oasis\.opendocument\.presentation" => "odp",
            "application/vnd\.oasis\.opendocument\.text" => "odt",
            "application/(msword|vnd\.(ms-word|openxmlformats-officedocument\.wordprocessingml.+))" => "doc",
            "application/(msexcel|vnd\.(ms-excel|openxmlformats-officedocument\.spreadsheetml.+))" => "xls",
            "application/(mspowerpoint|vnd\.(ms-powerpoint|openxmlformats-officedocument\.presentationml.+))" => "ppt",
        ],
    ];

    /** Largest image to decode, as GD needs at least 4 bytes per pixel */
    public const MAX_PIXELS = 64_000_000;

    /**
     * Check if an image file is small enough to decode, reading only its header
     */
    public static function canDecode(string $path): bool
    {
        $size = @getimagesize($path);
        return $size && $size[0] > 0 && $size[1] > 0 && $size[0] * $size[1] <= self::MAX_PIXELS;
    }

    /**
     * Get an icon name by MIME type
     *
     * Returns "_blank" when no icon matches
     */
    public static function mimeIcon(string $contentType): string
    {
        foreach (self::$mimeMap["icon"] as $regex => $name) {
            if (preg_match("@^" . $regex . "$@i", $contentType)) {
                return $name;
            }
        }

        return "_blank";
    }
}
