<?php

namespace App\Services\Newsletter;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class DocxIssueExtractor
{
    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    public function extract(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['document' => 'The DOCX file could not be opened.']);
        }

        try {
            $inflated = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $inflated += $zip->statIndex($i)['size'];
                $this->rejectIf($inflated > 80 * 1024 * 1024, 'The DOCX file is too large when extracted.');
            }
            $document = $this->xml($zip->getFromName('word/document.xml'), 8 * 1024 * 1024);
            $relations = $this->relationships($zip);
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('w', self::WORD);
            $xpath->registerNamespace('a', self::DRAWING);
            $xpath->registerNamespace('r', self::REL);
            $body = $xpath->query('/w:document/w:body')->item(0);
            $this->rejectIf(! $body, 'The DOCX has no document body.');

            $html = '';
            $title = null;
            $images = [];
            foreach ($body->childNodes as $block) {
                if (! $block instanceof DOMElement) {
                    continue;
                }
                $this->rejectIf($block->localName === 'tbl', 'This DOCX contains a table. Convert the table to text before import.');
                if ($block->localName !== 'p') {
                    continue;
                }
                $style = $xpath->evaluate('string(w:pPr/w:pStyle/@w:val)', $block);
                $text = trim($xpath->evaluate('string(.)', $block));
                if ($style === 'Title' && $title === null && $text !== '') {
                    $title = $text;
                    continue;
                }
                $content = $this->renderChildren($block, $relations, $zip, $images);
                if (trim(strip_tags($content)) === '' && ! str_contains($content, '<img')) {
                    continue;
                }
                $tag = in_array($style, ['Heading1', 'Heading2'], true) ? 'h2' : ($style === 'Heading3' ? 'h3' : 'p');
                $html .= "<$tag>$content</$tag>";
            }
            $this->rejectIf($title === null, 'Add a Title-style headline to the document before import.');
            $this->rejectIf(strlen($title) > 255 || $html === '' || strlen($html) > 250000,
                'The issue headline or content exceeds the supported length.');

            return ['title' => $title, 'html' => $html, 'images' => $images];
        } finally {
            $zip->close();
        }
    }

    private function renderChildren(DOMNode $parent, array $relations, ZipArchive $zip, array &$images): string
    {
        $html = '';
        foreach ($parent->childNodes as $node) {
            if (! $node instanceof DOMElement || in_array($node->localName, ['pPr', 'rPr'], true)) {
                continue;
            }
            if ($node->namespaceURI === self::WORD && $node->localName === 't') {
                $html .= e($node->textContent);
            } elseif ($node->namespaceURI === self::WORD && $node->localName === 'tab') {
                $html .= ' ';
            } elseif ($node->namespaceURI === self::WORD && $node->localName === 'br') {
                $html .= '<br>';
            } elseif ($node->namespaceURI === self::DRAWING && $node->localName === 'blip') {
                $id = $node->getAttributeNS(self::REL, 'embed');
                $path = $relations[$id] ?? null;
                $this->rejectIf(! $path || ! preg_match('~^word/media/[^/]+$~D', $path), 'An embedded image is missing.');
                $bytes = $zip->getFromName($path);
                $this->rejectIf(! is_string($bytes) || strlen($bytes) > 8 * 1024 * 1024, 'An embedded image is invalid or too large.');
                $mime = @getimagesizefromstring($bytes)['mime'] ?? null;
                $extension = match ($mime) {
                    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
                    default => null,
                };
                $this->rejectIf(! $extension, 'The DOCX contains an unsupported image format.');
                $key = count($images);
                $this->rejectIf($key >= 40, 'A DOCX may contain at most 40 images.');
                $images[] = ['bytes' => $bytes, 'extension' => $extension];
                $html .= '<img src="__DOCX_IMAGE_'.$key.'__" alt="">';
            } elseif ($node->namespaceURI === self::WORD && $node->localName === 'hyperlink') {
                $url = $relations[$node->getAttributeNS(self::REL, 'id')] ?? '';
                $content = $this->renderChildren($node, $relations, $zip, $images);
                $html .= preg_match('~^https?://~i', $url) ? '<a href="'.e($url).'">'.$content.'</a>' : $content;
            } else {
                $content = $this->renderChildren($node, $relations, $zip, $images);
                if ($node->namespaceURI === self::WORD && $node->localName === 'r') {
                    $bold = $node->getElementsByTagNameNS(self::WORD, 'b')->length > 0;
                    $italic = $node->getElementsByTagNameNS(self::WORD, 'i')->length > 0;
                    if ($bold) {
                        $content = '<strong>'.$content.'</strong>';
                    }
                    if ($italic) {
                        $content = '<em>'.$content.'</em>';
                    }
                }
                $html .= $content;
            }
        }

        return $html;
    }

    private function relationships(ZipArchive $zip): array
    {
        $xml = $this->xml($zip->getFromName('word/_rels/document.xml.rels'), 1024 * 1024);
        $relations = [];
        foreach ($xml->getElementsByTagName('Relationship') as $relation) {
            $target = $relation->getAttribute('Target');
            $relations[$relation->getAttribute('Id')] = $relation->getAttribute('TargetMode') === 'External'
                ? $target : 'word/'.ltrim($target, '/');
        }

        return $relations;
    }

    private function xml(string|false $source, int $max): DOMDocument
    {
        $this->rejectIf(! is_string($source) || strlen($source) > $max, 'The DOCX document structure is invalid.');
        $xml = new DOMDocument;
        $this->rejectIf(! @$xml->loadXML($source, LIBXML_NONET), 'The DOCX document structure is invalid.');

        return $xml;
    }

    private function rejectIf(bool $condition, string $message): void
    {
        if ($condition) {
            throw ValidationException::withMessages(['document' => $message]);
        }
    }
}
