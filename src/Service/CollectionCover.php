<?php

namespace App\Service;

use App\Entity\Collections;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A collection's cover: nothing (the default icon), the poster of one of its items, or a picture the user uploaded
 * (kept in public/uploads/covers, its file name in Collections::$thumbnail). At most one of the two is set.
 *
 * An uploaded picture is never stored as sent: it is redrawn as a small WebP, which leaves behind everything a camera
 * writes into the file besides the picture, such as where it was taken.
 *
 * The form offers it as one choice: "default", "upload" (the picture the collection already has) or "item-<entry id>",
 * plus a file input for a new picture.
 */
final class CollectionCover
{
    public const DEFAULT = 'default';
    public const UPLOAD = 'upload';

    /** Decoding takes about 5 bytes a pixel, so this and MEMORY go together. Above every ordinary phone photo. */
    public const MAX_PIXELS = 50_000_000;
    private const MEMORY = '384M';

    /** The longest side of a stored cover. */
    private const MAX_SIDE = 1200;

    public function __construct(#[Autowire('%kernel.project_dir%/public/uploads/covers')] private string $dir)
    {
    }

    /** The choice a collection is on now, to preselect it in the form. */
    public static function choiceOf(Collections $collection): string
    {
        return $collection->getThumbnail() ? self::UPLOAD : ($collection->getCoverEntry()?->getId() ? 'item-' . $collection->getCoverEntry()->getId() : self::DEFAULT);
    }

    /**
     * Applies what the form sent. A new file always wins (it is the picture); otherwise the choice decides: the current
     * picture is kept, an item of this collection with a poster becomes the cover, anything else means the default icon.
     * The uploaded file must already have been validated as an image.
     *
     * @return string|null the picture that was replaced, for deleteFile() once the collection is saved: deleting it here
     *                     would leave the collection pointing at nothing if the save failed
     */
    public function apply(Collections $collection, string $choice, ?UploadedFile $upload): ?string
    {
        $old = $collection->getThumbnail();
        if ($upload !== null) {
            $name = $this->store($upload->getPathname());
            $collection->setThumbnail($name)->setCoverEntry(null);

            return $old;
        }
        if ($choice === self::UPLOAD && $collection->getThumbnail()) {
            $collection->setCoverEntry(null);

            return null;
        }

        // only an item of this collection, with a poster, can be its cover
        $entry = null;
        if (preg_match('/^item-(\d+)$/', $choice, $m)) {
            foreach ($collection->getEntries() as $candidate) {
                if ($candidate->getId() === (int) $m[1] && $candidate->getItem()?->getPoster()) {
                    $entry = $candidate;
                }
            }
        }
        $collection->setThumbnail(null)->setCoverEntry($entry);

        return $old;
    }

    /**
     * "jpg", "png" or "webp" for a picture of one of those kinds, null for anything else. Reads the file's header with
     * getimagesize(), which unlike MIME guessing needs no PHP extension.
     */
    public static function imageExtension(string $path): ?string
    {
        return match (@getimagesize($path)[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };
    }

    /** Why a file can't be used as a cover, in words for the person who sent it; null when it can. */
    public static function problemWith(string $path): ?string
    {
        if (self::imageExtension($path) === null) {
            return 'Please upload a JPEG, PNG or WebP picture.';
        }
        [$width, $height] = getimagesize($path);
        if ($width * $height > self::MAX_PIXELS) {
            return sprintf('That picture is too large: %d megapixels at most.', self::MAX_PIXELS / 1_000_000);
        }

        return self::oneAtATime(static fn () => self::decode($path) !== null) ? null : 'That picture could not be read. Try saving it again as a JPEG or PNG.';
    }

    /**
     * Runs $work while no other request is working on a picture. A decoded picture can take 250 MB, so a few dozen at
     * once would use up the server's memory. Whatever $work decodes must be gone when it returns.
     */
    private static function oneAtATime(\Closure $work): mixed
    {
        $lock = fopen(sys_get_temp_dir() . '/hoardhq-cover.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            return $work();
        } finally {
            fclose($lock); // releases it
        }
    }

    private static function decode(string $path): ?\GdImage
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit >= 0 && $limit < ini_parse_quantity(self::MEMORY)) {
            ini_set('memory_limit', self::MEMORY); // for this request only
        }

        // damaged files make GD warn as well as fail
        return @imagecreatefromstring((string) file_get_contents($path)) ?: null;
    }

    /** Redraws an uploaded picture into the covers folder and returns its new file name. */
    private function store(string $path): string
    {
        if (($problem = self::problemWith($path)) !== null) {
            throw new \InvalidArgumentException($problem);
        }
        // phones often save a photo sideways and only note in the file which way up it goes
        $orientation = self::imageExtension($path) === 'jpg' ? (int) (@exif_read_data($path)['Orientation'] ?? 1) : 1;

        $name = bin2hex(random_bytes(8)) . '.webp';
        self::oneAtATime(fn () => $this->redraw($path, $orientation, $name));

        return $name;
    }

    /** Writes the picture at $path into the covers folder as $name: smaller, upright and as WebP. */
    private function redraw(string $path, int $orientation, string $name): void
    {
        $image = self::decode($path);
        imagepalettetotruecolor($image);
        $scale = self::MAX_SIDE / max(imagesx($image), imagesy($image));
        if ($scale < 1) {
            imagealphablending($image, false); // keeps transparency
            $image = imagescale($image, max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale)));
        }
        // after shrinking, so that turning takes little memory. EXIF value => [degrees anticlockwise, then mirrored]
        [$angle, $mirror] = [2 => [0, true], 3 => [180, false], 4 => [180, true], 5 => [270, true], 6 => [270, false], 7 => [90, true], 8 => [90, false]][$orientation] ?? [0, false];
        if ($angle) {
            $image = imagerotate($image, $angle, 0);
        }
        if ($mirror) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        imagesavealpha($image, true);

        is_dir($this->dir) || mkdir($this->dir, 0o777, true);
        if (!imagewebp($image, $this->dir . '/' . $name, 85)) {
            $this->deleteFile($name);
            throw new \RuntimeException('The cover could not be saved.');
        }
    }

    /** Removes an uploaded picture's file, if there is one by that name. */
    public function deleteFile(?string $name): void
    {
        // the name is one this class made; anything else in the column is never turned into a path
        if ($name && preg_match('/^[0-9a-f]{16}\.[a-z0-9]{2,5}$/', $name) && is_file($path = $this->dir . '/' . $name)) {
            unlink($path);
        }
    }
}
