<?php
declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Helper traversal DOM OOXML untuk DOMDocument PHP.
 */
final class XmlHelpers
{
    public const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    public const XML_NS = 'http://www.w3.org/XML/1998/namespace';
    public const REL_PKG_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    public const CONTENT_TYPES_NS = 'http://schemas.openxmlformats.org/package/2006/content-types';
    public const NUMBERING_REL_TYPE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering';
    public const NUMBERING_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml';

    public static function loadXml(string $xmlContent, string $errorMessage): DOMDocument
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;

        $prev = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xmlContent);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded || !$doc->documentElement) {
            throw new \RuntimeException($errorMessage);
        }

        return $doc;
    }

    /**
     * @return DOMElement[]
     */
    public static function getDirectChildren(?DOMNode $parent, string $localName): array
    {
        if (!$parent) {
            return [];
        }
        $matches = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                $matches[] = $child;
            }
        }
        return $matches;
    }

    public static function findFirstDescendant(DOMElement $root, string $localName): ?DOMElement
    {
        $queue = [$root];
        while ($queue !== []) {
            $curr = array_shift($queue);
            if ($curr !== $root && $curr->localName === $localName) {
                return $curr;
            }
            foreach ($curr->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $queue[] = $child;
                }
            }
        }
        return null;
    }

    public static function getWAttr(?DOMElement $el, string $localName): ?string
    {
        if (!$el) {
            return null;
        }
        if ($el->hasAttributeNS(self::W_NS, $localName)) {
            return $el->getAttributeNS(self::W_NS, $localName);
        }
        if ($el->hasAttribute('w:' . $localName)) {
            return $el->getAttribute('w:' . $localName);
        }
        if ($el->hasAttribute($localName)) {
            return $el->getAttribute($localName);
        }
        return null;
    }

    public static function setWAttr(DOMElement $el, string $localName, string $value): void
    {
        $el->setAttributeNS(self::W_NS, 'w:' . $localName, $value);
    }

    /**
     * @param string[] $localNames
     */
    public static function removeDirectChildren(DOMElement $parent, array $localNames): void
    {
        $targets = array_flip($localNames);
        for ($i = $parent->childNodes->length - 1; $i >= 0; $i--) {
            $child = $parent->childNodes->item($i);
            if ($child instanceof DOMElement && isset($targets[$child->localName])) {
                $parent->removeChild($child);
            }
        }
    }

    public static function isRunFlagEnabled(?DOMElement $rPr, string $tagLocalName): bool
    {
        if (!$rPr) {
            return false;
        }
        $flagEl = self::getDirectChildren($rPr, $tagLocalName)[0] ?? null;
        if (!$flagEl) {
            return false;
        }
        $val = self::getWAttr($flagEl, 'val');
        return $val !== '0' && $val !== 'false' && $val !== 'none';
    }

    /**
     * @param callable(string): bool $isTriggerHeading
     * @return array<int, array{tbl: DOMElement, afterHeading: bool}>
     */
    public static function collectBodyTablesWithHeadingFlag(DOMElement $body, callable $isTriggerHeading): array
    {
        $tables = [];
        $seenHeading = false;

        $scan = static function (DOMElement $container) use (&$scan, &$tables, &$seenHeading, $isTriggerHeading): void {
            foreach ($container->childNodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                if ($node->localName === 'p') {
                    if ($isTriggerHeading($node->textContent ?? '')) {
                        $seenHeading = true;
                    }
                } elseif ($node->localName === 'tbl') {
                    $tables[] = ['tbl' => $node, 'afterHeading' => $seenHeading];
                } elseif ($node->localName === 'sdt') {
                    $sdtContent = self::getDirectChildren($node, 'sdtContent')[0] ?? null;
                    if ($sdtContent) {
                        $scan($sdtContent);
                    }
                }
            }
        };

        $scan($body);
        return $tables;
    }
}
