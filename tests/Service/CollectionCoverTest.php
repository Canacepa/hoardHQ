<?php

namespace App\Tests\Service;

use App\Entity\CollectionItem;
use App\Entity\Collections;
use App\Entity\Items;
use App\Service\CollectionCover;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class CollectionCoverTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/hoardhq-covers-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        is_dir($this->dir) && rmdir($this->dir);
    }

    private function upload(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'png');
        // a real 1x1 PNG: the extension of the stored file comes from its content
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        return new UploadedFile($path, 'my cover.exe', null, null, true); // the client's name is never used
    }

    private function entry(Collections $collection, int $id, ?string $poster): CollectionItem
    {
        $entry = (new CollectionItem())->setCollection($collection)->setItem((new Items())->setName("Item $id")->setAttributes(['poster' => $poster]));
        (new \ReflectionProperty($entry, 'id'))->setValue($entry, $id);
        $collection->getEntries()->add($entry);

        return $entry;
    }

    public function testAnUploadedPictureBecomesTheCoverAndReplacesThePreviousOne(): void
    {
        $cover = new CollectionCover($this->dir);
        $collection = new Collections();

        $cover->apply($collection, CollectionCover::DEFAULT, $this->upload());
        $first = $collection->getThumbnail();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}\.webp$/', $first);
        $this->assertFileExists("$this->dir/$first");
        $this->assertSame("/uploads/covers/$first", $collection->getCoverUrl());
        $this->assertSame(CollectionCover::UPLOAD, CollectionCover::choiceOf($collection));

        $replaced = $cover->apply($collection, CollectionCover::UPLOAD, $this->upload());
        $this->assertFileExists("$this->dir/$first"); // still there until the collection is saved
        $cover->deleteFile($replaced);
        $this->assertFileDoesNotExist("$this->dir/$first");
        $this->assertFileExists("$this->dir/{$collection->getThumbnail()}");
    }

    public function testKeepingThePictureChoiceKeepsTheFile(): void
    {
        $cover = new CollectionCover($this->dir);
        $collection = new Collections();
        $cover->apply($collection, CollectionCover::UPLOAD, $this->upload());
        $name = $collection->getThumbnail();

        $cover->apply($collection, CollectionCover::UPLOAD, null);

        $this->assertSame($name, $collection->getThumbnail());
        $this->assertFileExists("$this->dir/$name");
    }

    public function testAnItemsPosterCanBeTheCoverAndDropsAnUploadedPicture(): void
    {
        $cover = new CollectionCover($this->dir);
        $collection = new Collections();
        $cover->apply($collection, CollectionCover::UPLOAD, $this->upload());
        $file = $collection->getThumbnail();
        $entry = $this->entry($collection, 7, 'https://img/alien.jpg');

        $cover->deleteFile($cover->apply($collection, 'item-7', null));

        $this->assertSame($entry, $collection->getCoverEntry());
        $this->assertSame('https://img/alien.jpg', $collection->getCoverUrl());
        $this->assertNull($collection->getThumbnail());
        $this->assertFileDoesNotExist("$this->dir/$file");
        $this->assertSame('item-7', CollectionCover::choiceOf($collection));
    }

    public function testOnlyAnItemOfThisCollectionWithAPosterCanBeTheCover(): void
    {
        $cover = new CollectionCover($this->dir);
        $collection = new Collections();
        $this->entry($collection, 1, null);
        $this->entry(new Collections(), 2, 'https://img/x.jpg'); // another collection's item

        foreach (['item-1', 'item-2', 'item-99', 'item-x', 'nonsense'] as $choice) {
            $cover->apply($collection, $choice, null);
            $this->assertNull($collection->getCoverUrl(), $choice);
            $this->assertSame(CollectionCover::DEFAULT, CollectionCover::choiceOf($collection), $choice);
        }
    }

    public function testTheDefaultIconClearsEverythingAndItsFile(): void
    {
        $cover = new CollectionCover($this->dir);
        $collection = new Collections();
        $cover->apply($collection, CollectionCover::DEFAULT, $this->upload());
        $file = $collection->getThumbnail();

        $cover->deleteFile($cover->apply($collection, CollectionCover::DEFAULT, null));

        $this->assertNull($collection->getCoverUrl());
        $this->assertFileDoesNotExist("$this->dir/$file");
    }

    public function testChoosingThePictureWhenThereIsNoneFallsBackToTheDefaultIcon(): void
    {
        $collection = new Collections();

        (new CollectionCover($this->dir))->apply($collection, CollectionCover::UPLOAD, null);

        $this->assertNull($collection->getCoverUrl());
    }

    public function testOnlyJpegPngAndWebpPicturesAreAccepted(): void
    {
        $text = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($text, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        $this->assertNull(CollectionCover::imageExtension($text));
        $this->assertNull(CollectionCover::imageExtension('/no/such/file'));
        $this->assertSame('png', CollectionCover::imageExtension($this->upload()->getPathname()));
        $this->expectException(\InvalidArgumentException::class);
        (new CollectionCover($this->dir))->apply(new Collections(), CollectionCover::UPLOAD, new UploadedFile($text, 'x.png', null, null, true));
    }

    /** Saves what GD draws to a temporary file, as an upload would arrive. */
    private function picture(\GdImage $image, string $write = 'imagepng'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pic');
        $write($image, $path);

        return $path;
    }

    private function stored(string $path): string
    {
        $collection = new Collections();
        (new CollectionCover($this->dir))->apply($collection, CollectionCover::UPLOAD, new UploadedFile($path, 'x', null, null, true));

        return "$this->dir/{$collection->getThumbnail()}";
    }

    public function testWhatTheCameraWroteIsDroppedAndASidewaysPhotoIsTurnedUpright(): void
    {
        $photo = imagecreatetruecolor(64, 32);
        imagefilledrectangle($photo, 0, 0, 31, 31, 0xff0000); // left half red
        imagefilledrectangle($photo, 32, 0, 63, 31, 0x0000ff); // right half blue
        $jpeg = file_get_contents($this->picture($photo, 'imagejpeg'));
        // an EXIF block saying "turn a quarter clockwise" (orientation 6), with a note standing in for the location
        $note = "GPS-SECRET\0";
        $tiff = "II*\0" . pack('V', 8) . pack('v', 2)
            . pack('vvVV', 0x010E, 2, \strlen($note), 38) // ImageDescription
            . pack('vvVV', 0x0112, 3, 1, 6) // Orientation
            . pack('V', 0) . $note;
        $exif = "Exif\0\0" . $tiff;
        $path = tempnam(sys_get_temp_dir(), 'jpg');
        file_put_contents($path, substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', \strlen($exif) + 2) . $exif . substr($jpeg, 2));
        $this->assertSame(6, exif_read_data($path)['Orientation']);

        $file = $this->stored($path);

        $this->assertStringNotContainsString('GPS-SECRET', file_get_contents($file));
        $this->assertStringNotContainsStringIgnoringCase('exif', file_get_contents($file));
        $image = imagecreatefromwebp($file);
        $this->assertSame([32, 64], [imagesx($image), imagesy($image)]);
        $top = imagecolorsforindex($image, imagecolorat($image, 16, 8));
        $bottom = imagecolorsforindex($image, imagecolorat($image, 16, 56));
        $this->assertGreaterThan($top['blue'], $top['red']); // clockwise, so the left side went to the top
        $this->assertGreaterThan($bottom['red'], $bottom['blue']);
    }

    public function testALargePictureIsShrunkASmallOneIsNotAndTransparencyStays(): void
    {
        $clear = static function (int $width, int $height): \GdImage {
            $image = imagecreatetruecolor($width, $height);
            imagealphablending($image, false);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            imagesavealpha($image, true);

            return $image;
        };
        foreach ([[[2400, 600], [1200, 300]], [[300, 200], [300, 200]]] as [[$width, $height], $expected]) {
            $image = imagecreatefromwebp($this->stored($this->picture($clear($width, $height))));

            $this->assertSame($expected, [imagesx($image), imagesy($image)]);
            $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 5, 5))['alpha']);
        }
    }

    public function testADamagedOrHugePictureIsRefusedAndNothingIsStored(): void
    {
        $header = static function (int $width, int $height): string { // a PNG that stops after saying its size
            $path = tempnam(sys_get_temp_dir(), 'png');
            file_put_contents($path, "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $width, $height) . "\x08\x06\0\0\0" . pack('N', 0));

            return $path;
        };

        $this->assertStringContainsString('could not be read', CollectionCover::problemWith($header(10, 10)));
        $this->assertStringContainsString('too large', CollectionCover::problemWith($header(10_000, 6_000)));
        try {
            $this->stored($header(10, 10));
            $this->fail('a damaged picture was stored');
        } catch (\InvalidArgumentException) {
            $this->assertSame([], glob($this->dir . '/*'));
        }
    }

    public function testOnlyOnePictureIsDecodedAtATime(): void
    {
        // another request is working on a picture
        $lock = fopen(sys_get_temp_dir() . '/hoardhq-cover.lock', 'c');
        flock($lock, LOCK_EX);
        $code = 'require $argv[1]; echo App\\Service\\CollectionCover::problemWith($argv[2]) ?? "read";';
        $other = proc_open(
            [PHP_BINARY, '-d', 'extension=gd', '-d', 'display_startup_errors=0', '-r', $code, '--', \dirname(__DIR__, 2) . '/vendor/autoload.php', $this->upload()->getPathname()],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        sleep(2);
        $this->assertTrue(proc_get_status($other)['running'], 'it did not wait');
        fclose($lock);
        $this->assertStringEndsWith('read', stream_get_contents($pipes[1]));
        proc_close($other);
    }

    public function testOnlyFilesThisClassMadeAreEverDeleted(): void
    {
        mkdir($this->dir);
        file_put_contents("$this->dir/keep.txt", 'x');
        (new CollectionCover($this->dir))->deleteFile('../keep.txt');
        (new CollectionCover($this->dir))->deleteFile('keep.txt');

        $this->assertFileExists("$this->dir/keep.txt");
    }
}
