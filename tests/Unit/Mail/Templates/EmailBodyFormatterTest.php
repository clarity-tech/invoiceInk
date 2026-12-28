<?php

use App\Enums\EmailTemplateType;
use App\Mail\Templates\DefaultEmailTemplates;
use App\Mail\Templates\EmailBodyFormatter;
use Dom\HTMLDocument;

/**
 * The markup as a parser reads it, so two bodies compare equal however their
 * text happens to be escaped.
 */
function parsedEmailBody(string $html): string
{
    return HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR, 'UTF-8')->body->innerHTML;
}

it('keeps a default template as written', function (EmailTemplateType $type) {
    $body = DefaultEmailTemplates::get($type)['body'];

    expect(parsedEmailBody(EmailBodyFormatter::format($body)))->toBe(parsedEmailBody($body));
})->with(EmailTemplateType::cases());

it('keeps everything the editor can produce', function () {
    $link = 'target="_blank" rel="noopener noreferrer nofollow"';
    $body = '<h2>Two</h2><h3>Three</h3>'
        .'<p><strong>b</strong> <em>i</em> <u>u</u> <s>s</s> <code>c</code><br>next '
        .'<a '.$link.' href="https://example.com/a?x=1&amp;y=2">web</a> '
        .'<a '.$link.' href="mailto:accounts@example.test">mail</a> '
        .'<a href="tel:+10000000000">phone</a> <a href="#preview">here</a></p>'
        .'<ul><li><p>one</p></li></ul><ol start="3"><li><p>three</p></li></ol>'
        .'<ol type="a"><li><p>lettered</p></li></ol>'
        .'<blockquote><p>quote</p></blockquote>'
        .'<pre><code>let a = 1;</code></pre><hr><div>₹ café — done</div>';

    expect(parsedEmailBody(EmailBodyFormatter::format($body)))->toBe(parsedEmailBody($body));
});

it('keeps the whole of a long body', function () {
    $body = str_repeat('<p>One line of a long email.</p>', 4000);

    expect(strlen($body))->toBeGreaterThan(100_000)
        ->and(substr_count(EmailBodyFormatter::format($body), '</p>'))->toBe(4000);
});

it('keeps the words inside formatting the editor does not offer', function () {
    $formatted = EmailBodyFormatter::format(
        '<h1>Title</h1><table><tbody><tr><td>Cell</td></tr></tbody></table><span>Aside</span>',
    );

    expect($formatted)->toContain('Title', 'Cell', 'Aside')
        ->not->toContain('<h1', '<table', '<td', '<span');
});

it('drops what the editor does not produce', function (string $body, string $kept) {
    expect(parsedEmailBody(EmailBodyFormatter::format($body)))->toBe($kept);
})->with([
    'an event attribute' => ['<p onclick="return false">Hi</p>', '<p>Hi</p>'],
    'inline styles' => ['<p style="position: fixed">Hi</p>', '<p>Hi</p>'],
    'classes, ids and data attributes' => ['<p class="fixed" id="x" data-note="1">Hi</p>', '<p>Hi</p>'],
    'a script link' => ['<a href="javascript:void(0)">Hi</a>', '<a>Hi</a>'],
    'a data link' => ['<a href="data:text/plain,hi">Hi</a>', '<a>Hi</a>'],
    'an image' => ['<p>Hi<img src="https://example.com/a.png"></p>', '<p>Hi</p>'],
    'a script and its contents' => ['<p>Hi</p><script>void 0</script>', '<p>Hi</p>'],
    'a stylesheet and a frame' => ['<p>Hi</p><style>p {}</style><iframe src="https://example.com"></iframe>', '<p>Hi</p>'],
    'a comment' => ['<p>Hi<!-- note --></p>', '<p>Hi</p>'],
]);
