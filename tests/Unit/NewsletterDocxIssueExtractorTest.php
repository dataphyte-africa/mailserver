<?php

namespace Tests\Unit;

use App\Services\Newsletter\DocxIssueExtractor;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class NewsletterDocxIssueExtractorTest extends TestCase
{
    public function test_it_extracts_a_headline_body_link_and_embedded_image_without_unsafe_markup(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'issue-docx-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><w:body>
<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr><w:r><w:t>Election briefing</w:t></w:r></w:p>
<w:p><w:r><w:t>Intro &amp; context &lt;script&gt;</w:t></w:r></w:p>
<w:p><w:hyperlink r:id="rLink"><w:r><w:t>Read report</w:t></w:r></w:hyperlink></w:p>
<w:p><w:r><w:drawing><a:blip r:embed="rImage"/></w:drawing></w:r></w:p>
</w:body></w:document>
XML);
        $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Relationships><Relationship Id="rLink" Target="https://example.org/report" TargetMode="External"/><Relationship Id="rImage" Target="media/image1.png"/></Relationships>
XML);
        $zip->addFromString('word/media/image1.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/5e8AAAAASUVORK5CYII='));
        $zip->close();

        try {
            $issue = (new DocxIssueExtractor)->extract($path);
            $this->assertSame('Election briefing', $issue['title']);
            $this->assertStringContainsString('<p>Intro &amp; context &lt;script&gt;</p>', $issue['html']);
            $this->assertStringContainsString('<a href="https://example.org/report">Read report</a>', $issue['html']);
            $this->assertStringContainsString('<img src="__DOCX_IMAGE_0__" alt="">', $issue['html']);
            $this->assertCount(1, $issue['images']);
        } finally {
            unlink($path);
        }
    }
}
