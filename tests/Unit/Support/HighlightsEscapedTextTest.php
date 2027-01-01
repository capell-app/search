<?php

declare(strict_types=1);

use Capell\Search\Support\HighlightsEscapedText;

test('each word of a query is marked, also when the words stand apart', function (): void {
    expect(HighlightsEscapedText::apply('Opening hours: closed on Sunday', 'opening sunday'))
        ->toBe('<mark>Opening</mark> hours: closed on <mark>Sunday</mark>');
});

test('a word with an umlaut is marked in capitals and in small letters', function (): void {
    expect(HighlightsEscapedText::apply('Über uns', 'über'))->toBe('<mark>Über</mark> uns');
});

test('a word of a query never cuts an entity or marks the middle of another word', function (): void {
    expect(HighlightsEscapedText::apply('Tom &amp; Jerry on a stamp', 'amp jerry'))
        ->toBe('Tom &amp; <mark>Jerry</mark> on a stamp');
});
