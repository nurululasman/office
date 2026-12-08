<?php

namespace App\Services\Quotations;

final class QuotationPdfPageInspector
{
    public const SIGNATURE_PROBE_URI = 'https://office.invalid/#quotation-signature-page-probe';

    public function pageCount(string $pdfContents): int
    {
        $objects = $this->extractObjects($pdfContents);
        $pageIds = $this->orderedPageObjectIds($objects);

        if ($pageIds !== []) {
            return count($pageIds);
        }

        if (preg_match_all('/\/Type\s*\/Pages\b[^>]*\/Count\s+(\d+)/s', $pdfContents, $matches) > 0) {
            return max(array_map('intval', $matches[1]));
        }

        return preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdfContents) ?: 0;
    }

    public function markerPageNumber(string $pdfContents, string $markerUri = self::SIGNATURE_PROBE_URI): ?int
    {
        $objects = $this->extractObjects($pdfContents);
        $pageIds = $this->orderedPageObjectIds($objects);

        if ($pageIds === []) {
            return null;
        }

        $markerObjectIds = [];
        foreach ($objects as $objectId => $body) {
            if (str_contains($body, $markerUri)) {
                $markerObjectIds[$objectId] = true;
            }
        }

        if ($markerObjectIds === []) {
            return null;
        }

        foreach ($pageIds as $index => $pageObjectId) {
            $pageBody = $objects[$pageObjectId] ?? '';
            if (str_contains($pageBody, $markerUri)) {
                return $index + 1;
            }

            foreach ($this->pageAnnotationObjectIds($pageBody, $objects) as $annotId) {
                if (isset($markerObjectIds[$annotId])) {
                    return $index + 1;
                }
            }
        }

        return null;
    }

    public function injectSignatureProbe(string $html, string $markerUri = self::SIGNATURE_PROBE_URI): ?string
    {
        $pattern = '/(<section\b[^>]*\bclass\s*=\s*(["\'])[^"\']*\bsignatures\b[^"\']*\2[^>]*>)/i';
        if (preg_match($pattern, $html) !== 1) {
            return null;
        }

        $escapedUri = htmlspecialchars($markerUri, ENT_QUOTES, 'UTF-8');
        $probeLink = '<a href="'.$escapedUri.'" style="position:absolute;top:0;left:0;font-size:1pt;line-height:1;color:transparent;text-decoration:none;" aria-hidden="true">.</a>';
        $probedHtml = preg_replace($pattern, '$1'.$probeLink, $html, 1);

        if (! is_string($probedHtml)) {
            return null;
        }

        $probeStyle = '<style>.signatures { position: relative !important; }</style>';
        if (stripos($probedHtml, '</head>') !== false) {
            $withStyle = preg_replace('/<\/head>/i', $probeStyle.'</head>', $probedHtml, 1);
            if (is_string($withStyle)) {
                return $withStyle;
            }
        }

        return $probeStyle.$probedHtml;
    }

    /**
     * @return array<int, string>
     */
    private function extractObjects(string $pdfContents): array
    {
        $objects = [];
        if (preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)endobj/s', $pdfContents, $matches, PREG_SET_ORDER) === false) {
            return $objects;
        }

        foreach ($matches as $match) {
            $objects[(int) $match[1]] = $match[2];
        }

        return $objects;
    }

    /**
     * @param  array<int, string>  $objects
     * @return list<int>
     */
    private function orderedPageObjectIds(array $objects): array
    {
        $rootPagesId = null;
        $fallbackPagesId = null;
        $maxCount = -1;

        foreach ($objects as $objectId => $body) {
            if (preg_match('/\/Type\s*\/Pages\b/', $body) !== 1) {
                continue;
            }

            if (preg_match('/\/Parent\s+\d+\s+\d+\s+R/', $body) !== 1) {
                $rootPagesId = $objectId;

                break;
            }

            if (preg_match('/\/Count\s+(\d+)/', $body, $countMatch) === 1 && (int) $countMatch[1] > $maxCount) {
                $maxCount = (int) $countMatch[1];
                $fallbackPagesId = $objectId;
            }
        }

        $startId = $rootPagesId ?? $fallbackPagesId;
        if ($startId !== null) {
            $visited = [];
            $collected = $this->collectPageIdsFromNode($startId, $objects, $visited);
            if ($collected !== []) {
                return $collected;
            }
        }

        $pageIds = [];
        foreach ($objects as $objectId => $body) {
            if (preg_match('/\/Type\s*\/Page\b(?!s)/', $body) === 1) {
                $pageIds[] = $objectId;
            }
        }

        return $pageIds;
    }

    /**
     * @param  array<int, string>  $objects
     * @param  array<int, bool>  $visited
     * @return list<int>
     */
    private function collectPageIdsFromNode(int $nodeId, array $objects, array &$visited): array
    {
        if (isset($visited[$nodeId]) || ! isset($objects[$nodeId])) {
            return [];
        }
        $visited[$nodeId] = true;

        $body = $objects[$nodeId];
        if (preg_match('/\/Type\s*\/Page\b(?!s)/', $body) === 1) {
            return [$nodeId];
        }

        if (preg_match('/\/Kids\s*\[(.*?)\]/s', $body, $kidsMatch) !== 1) {
            return [];
        }

        $pageIds = [];
        if (preg_match_all('/(\d+)\s+\d+\s+R/', $kidsMatch[1], $refMatches) > 0) {
            foreach ($refMatches[1] as $childId) {
                $pageIds = [...$pageIds, ...$this->collectPageIdsFromNode((int) $childId, $objects, $visited)];
            }
        }

        return $pageIds;
    }

    /**
     * @param  array<int, string>  $objects
     * @return list<int>
     */
    private function pageAnnotationObjectIds(string $pageBody, array $objects): array
    {
        $rawAnnots = null;
        if (preg_match('/\/Annots\s*\[(.*?)\]/s', $pageBody, $inlineMatch) === 1) {
            $rawAnnots = $inlineMatch[1];
        } elseif (preg_match('/\/Annots\s+(\d+)\s+\d+\s+R/', $pageBody, $refMatch) === 1) {
            $rawAnnots = $objects[(int) $refMatch[1]] ?? null;
        }

        if (! is_string($rawAnnots) || $rawAnnots === '') {
            return [];
        }

        if (preg_match_all('/(\d+)\s+\d+\s+R/', $rawAnnots, $annotMatches) === false) {
            return [];
        }

        return array_map('intval', $annotMatches[1]);
    }
}
