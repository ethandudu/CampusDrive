<?php

namespace Tests\Unit;

use CampusDrive\Infrastructure\Storage\FileName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileNameTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function names(): array
    {
        return [
            'right extension' => ['Cours 1.pdf', 'file_a.pdf', 'Cours 1.pdf'],
            'upper case kept' => ['PHOTO.JPG', 'file_a.jpg', 'PHOTO.JPG'],
            'other spelling kept' => ['photo.jpeg', 'file_a.jpg', 'photo.jpeg'],
            'no extension' => ['Chapitre 1.2 – Algèbre ?', 'file_a.docx', 'Chapitre 1.2 – Algèbre ?.docx'],
            'program' => ['examen.bat', 'file_a.gif', 'examen.bat.gif'],
            'web application' => ['cours.pdf.hta', 'file_a.pdf', 'cours.pdf.hta.pdf'],
            'trailing dot and space' => ['examen.bat. ', 'file_a.gif', 'examen.bat..gif'],
            'reversed text' => ["exam\u{202E}fdp.bat", 'file_a.gif', 'examfdp.bat.gif'],
            'control characters' => ["a\r\nb\0.pdf", 'file_a.pdf', 'ab.pdf'],
            'only an extension' => ['.pdf', 'file_a.pdf', 'file.pdf'],
            'empty' => ['  ', 'file_a.png', 'file.png'],
            'invalid UTF-8' => ["caf\xE9.pdf", 'file_a.pdf', 'caf?.pdf'],
            'old type' => ['notes.zip', 'file_a.zip', 'notes.zip'],
        ];
    }

    #[DataProvider('names')]
    public function testTheNameEndsWithTheExtensionOfTheStoredFile(string $name, string $storedName, string $expected): void
    {
        $this->assertSame($expected, FileName::withStoredExtension($name, $storedName));
        // Applying it again, as the download does, changes nothing.
        $this->assertSame($expected, FileName::withStoredExtension($expected, $storedName));
    }

    public function testALongNameKeepsItsExtension(): void
    {
        $name = FileName::withStoredExtension(str_repeat('é', 300) . '.pdf', 'file_a.pdf');
        $this->assertSame(255, mb_strlen($name));
        $this->assertStringEndsWith('é.pdf', $name);
    }

    public function testTheDownloadHeaderIsEncodedAndOnlyDisplaysKnownTypes(): void
    {
        $this->assertSame(
            'inline; filename="R_sum_ 100_.pdf"; filename*=UTF-8\'\'R%C3%A9sum%C3%A9%20100%25.pdf',
            FileName::contentDisposition('Résumé 100%.pdf', 'file_a.pdf')
        );
        $this->assertSame(
            'attachment; filename="a_; filename=_x.bat.docx"; filename*=UTF-8\'\'a_%3B%20filename%3D_x.bat.docx',
            FileName::contentDisposition('a"; filename="x.bat', 'file_a.docx')
        );
        $this->assertStringContainsString('filename=".._.._a_b.gif"', FileName::contentDisposition('../..\\a:b.gif', 'file_a.gif'));
    }
}
