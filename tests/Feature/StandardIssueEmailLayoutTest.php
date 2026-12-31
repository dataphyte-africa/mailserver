<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\TestCase;
use Tests\CreatesApplication;

class StandardIssueEmailLayoutTest extends TestCase
{
    use CreatesApplication;

    public function test_product_banner_replaces_collection_logo_and_spans_email_width(): void
    {
        $html = view('emails.standard-issue', [
            'subject' => 'Issue subject',
            'productName' => 'The NEDO Brief',
            'entryTitle' => 'Issue headline',
            'content' => '<p>Issue body</p>',
            'collectionLogo' => 'https://example.test/foundation-logo.png',
            'heroImageUrl' => 'https://example.test/nedo-banner.png',
        ])->render();

        $document = new DOMDocument;
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $banner = $xpath->query('//img[@src="https://example.test/nedo-banner.png"]')->item(0);

        $this->assertNotNull($banner);
        $this->assertSame('640', $banner->getAttribute('width'));
        $this->assertSame('padding:0;', $banner->parentNode->getAttribute('style'));
        $this->assertSame(0, $xpath->query('//img[@src="https://example.test/foundation-logo.png"]')->length);
        $this->assertSame(0, $xpath->query('//p[normalize-space()="The NEDO Brief"]')->length);
        $this->assertSame(0, $xpath->query('//h1')->length);
    }

    public function test_collection_header_remains_when_product_has_no_banner(): void
    {
        $html = view('emails.standard-issue', [
            'subject' => 'Issue subject',
            'productName' => 'The NEDO Brief',
            'entryTitle' => 'Issue headline',
            'content' => '<p>Issue body</p>',
            'collectionLogo' => 'https://example.test/foundation-logo.png',
            'heroImageUrl' => null,
        ])->render();

        $this->assertStringContainsString('foundation-logo.png', $html);
        $this->assertStringNotContainsString('nedo-banner.png', $html);
        $this->assertStringContainsString('<h1>Issue headline</h1>', $html);
    }
}
