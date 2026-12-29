<?php
declare(strict_types=1);

namespace App\Test\Support;

use DOMDocument;
use DOMXPath;

/**
 * For integration tests that must prove two answers are indistinguishable (AC-MD-1: no existence oracle).
 */
trait ComparesResponsesTrait
{
    /**
     * Nodes of the HTML of the last response.
     *
     * @param string $query XPath query.
     * @return list<\DOMNode>
     */
    private function htmlNodes(string $query): array
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . (string)$this->_response->getBody());
        libxml_clear_errors();

        return iterator_to_array((new DOMXPath($document))->query($query), false);
    }

    /**
     * Texts of the page that are exactly this unit number. Searching the whole page instead also finds the random
     * digits of the CSRF tokens and form names, so a short number would appear by chance.
     *
     * @param string $number Unit number, without quotes.
     * @return list<\DOMNode>
     */
    private function unitsShown(string $number): array
    {
        return $this->htmlNodes("//body//text()[normalize-space()='" . $number . "']");
    }

    /**
     * What a response tells the client, minus what always differs between two requests: the requested address (the
     * not-found page echoes it), the CSRF token and form name of the layout, and the headers that carry a cookie, a
     * date or the length of a body that echoes the address.
     *
     * @return array{int, string, array<string, string>}
     */
    private function outcome(): array
    {
        $body = (string)$this->_response->getBody();
        $body = (string)preg_replace(
            ['#/developments/[^\'"<\s]*#', '#name="post_\w+"#', '#post_\w+#', '#value="[^"]{60,}"#'],
            ['<url>', 'name="<form>"', '<form>', 'value="<token>"'],
            $body,
        );
        $headers = [];
        foreach ($this->_response->getHeaders() as $name => $values) {
            if (in_array(strtolower($name), ['set-cookie', 'date', 'content-length', 'x-csrf-token'], true)) {
                continue;
            }
            $headers[$name] = implode(', ', $values);
        }
        ksort($headers);

        return [$this->_response->getStatusCode(), $body, $headers];
    }
}
