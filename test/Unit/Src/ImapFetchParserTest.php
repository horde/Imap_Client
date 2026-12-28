<?php

declare(strict_types=1);

/**
 * Copyright 2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @copyright 2026 Horde LLC
 * @license   http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Imap\Client\Test\Unit\Src;

use Horde\Imap\Client\ImapFetchParser;
use Horde\Imap\Client\ImapFetchQuery;
use Horde\Imap\Client\ImapFetchResult;
use Horde\Imap\Client\ImapResponse;
use Horde\Imap\Client\ImapResponseParser;
use Horde\Imap\Client\ImapTokenizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImapFetchParser::class)]
class ImapFetchParserTest extends TestCase
{
    /**
     * Tokenize and response-parse a single wire line. The parser is exercised against real
     * {@see ImapTokenizer} output rather than hand-built token arrays.
     */
    private function response(string $line): ImapResponse
    {
        $socket = new InMemoryImapSocket($line . "\r\n");
        $tokenizer = new ImapTokenizer($socket);

        return ImapResponseParser::parse($tokenizer->readLine());
    }

    private function parse(string $line, ?ImapFetchQuery $query = null): ImapFetchResult
    {
        $parsed = ImapFetchParser::parse($this->response($line), $query ?? new ImapFetchQuery());
        self::assertNotNull($parsed);

        return $parsed['result'];
    }

    public function testNonFetchResponseReturnsNull(): void
    {
        $parsed = ImapFetchParser::parse($this->response('* 1 EXISTS'), new ImapFetchQuery());

        self::assertNull($parsed);
    }

    public function testTaggedResponseReturnsNull(): void
    {
        $parsed = ImapFetchParser::parse($this->response('A1 OK FETCH completed.'), new ImapFetchQuery());

        self::assertNull($parsed);
    }

    public function testSequenceNumberAndUid(): void
    {
        $parsed = ImapFetchParser::parse($this->response('* 5 FETCH (UID 4211)'), new ImapFetchQuery());

        self::assertNotNull($parsed);
        self::assertSame(5, $parsed['seq']);
        self::assertSame(4211, $parsed['result']->getUid());
    }

    public function testFlags(): void
    {
        $result = $this->parse('* 1 FETCH (FLAGS (\Seen \Answered $label1))');

        self::assertSame(['\Seen', '\Answered', '$label1'], $result->getFlags());
    }

    public function testRfc822Size(): void
    {
        $result = $this->parse('* 1 FETCH (RFC822.SIZE 8642)');

        self::assertSame(8642, $result->getSize());
    }

    public function testInternalDate(): void
    {
        $result = $this->parse('* 1 FETCH (INTERNALDATE "17-Jul-1996 02:44:25 -0700")');

        self::assertSame('1996-07-17 02:44:25', $result->getImapDate()->format('Y-m-d H:i:s'));
    }

    public function testMalformedInternalDateFallsBackToEpoch(): void
    {
        $result = $this->parse('* 1 FETCH (INTERNALDATE "not-a-date")');

        self::assertSame(0, $result->getImapDate()->getTimestamp());
    }

    public function testModSeq(): void
    {
        $result = $this->parse('* 1 FETCH (MODSEQ (624140003))');

        self::assertSame(624140003, $result->getModSeq());
    }

    public function testEnvelopeFieldsAndAddresses(): void
    {
        $env = '("Wed, 17 Jul 1996 02:23:25 -0700" "Test subject" '
            . '(("Alice" NIL "alice" "a.com")) '  // from
            . 'NIL '                               // sender (falls back to from)
            . 'NIL '                               // reply-to (falls back to from)
            . '(("Bob" NIL "bob" "b.com")) '       // to
            . 'NIL NIL '                           // cc, bcc
            . '"<reply@a.com>" "<msg1@a.com>")';   // in-reply-to, message-id
        $result = $this->parse('* 1 FETCH (ENVELOPE ' . $env . ')');

        $envelope = $result->getEnvelope();
        self::assertSame('Wed, 17 Jul 1996 02:23:25 -0700', $envelope->date);
        self::assertSame('Test subject', $envelope->subject);
        self::assertSame('alice@a.com', $envelope->from->addresses()[0]->bareAddress());
        self::assertSame('bob@b.com', $envelope->to->addresses()[0]->bareAddress());
        self::assertSame('<reply@a.com>', $envelope->inReplyTo);
        self::assertSame('<msg1@a.com>', $envelope->messageId);
    }

    public function testEnvelopeNilSenderAndReplyToFallBackToFrom(): void
    {
        $env = '(NIL NIL (("Alice" NIL "alice" "a.com")) NIL NIL NIL NIL NIL NIL NIL)';
        $result = $this->parse('* 1 FETCH (ENVELOPE ' . $env . ')');

        $envelope = $result->getEnvelope();
        self::assertSame('alice@a.com', $envelope->sender->addresses()[0]->bareAddress());
        self::assertSame('alice@a.com', $envelope->replyTo->addresses()[0]->bareAddress());
    }

    public function testEnvelopeAddressGroup(): void
    {
        // A group: Start marker (host NIL, mailbox non-NIL), one member,
        // end marker (host NIL, mailbox NIL). RFC 3501 §7.4.2.
        $to = '((NIL NIL "friends" NIL) ("Bob" NIL "bob" "b.com") (NIL NIL NIL NIL))';
        $env = '(NIL NIL NIL NIL NIL ' . $to . ' NIL NIL NIL NIL)';
        $result = $this->parse('* 1 FETCH (ENVELOPE ' . $env . ')');

        // The group is preserved as a Group in the list. addresses()
        // flattens groups, so iterate the list to see the group itself.
        $items = iterator_to_array($result->getEnvelope()->to);
        self::assertCount(1, $items);
        self::assertInstanceOf(\Horde\Mail\Rfc822\Group::class, $items[0]);
        self::assertSame('friends', $items[0]->groupname);
        self::assertSame('bob@b.com', $items[0]->addresses->addresses()[0]->bareAddress());
    }

    public function testBodyStructureSinglePart(): void
    {
        $bs = '("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 128 4)';
        $result = $this->parse('* 1 FETCH (BODYSTRUCTURE ' . $bs . ')', (new ImapFetchQuery())->structure());

        $structure = $result->getStructure();
        self::assertSame('text/plain', $structure->fullType());
        self::assertSame('utf-8', $structure->charset());
    }

    public function testBodyStructureMultipartYieldsCanonicalIds(): void
    {
        $bs = '(("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5)'
            . '("text" "html" NIL NIL NIL "base64" 200 8) "alternative")';
        $result = $this->parse('* 2 FETCH (BODYSTRUCTURE ' . $bs . ')', (new ImapFetchQuery())->structure());

        self::assertSame('multipart/alternative', $result->getStructure()->fullType());

        $parts = [];

        foreach ($result->getParts() as $id => $part) {
            $parts[$id] = $part->fullType();
        }

        self::assertSame(['1' => 'text/plain', '2' => 'text/html'], $parts);
    }

    public function testBodyStructurePreservesContentDispositionFromIssue55(): void
    {
        $bodyStructure = '((("text" "plain" ("charset" "ISO-8859-1") NIL NIL '
            . '"quoted-printable" 1431 35 NIL NIL NIL NIL) '
            . '("text" "html" ("charset" "ISO-8859-1") NIL NIL "quoted-printable" '
            . '5381 91 NIL NIL NIL NIL) "alternative" '
            . '("boundary" "----=_Part_514_1435718703.1792158319440") NIL NIL NIL) '
            . '("image" "png" ("name" "Image_2026-10-16_06-44-30.png") '
            . '"<909a96b3-b806-4cd3-ad95-cee73a15c453@Image_0_>" NIL "base64" '
            . '309532 NIL ("inline" ("filename" "Image_2026-10-16_06-44-30.png")) '
            . 'NIL NIL) "mixed" '
            . '("boundary" "----=_Part_515_168023386.1792158319440") NIL NIL NIL)';
        $result = $this->parse(
            '* 9 FETCH (UID 3188 BODYSTRUCTURE ' . $bodyStructure . ')',
            (new ImapFetchQuery())->structure(),
        );

        $parts = iterator_to_array($result->getParts());
        self::assertArrayHasKey('2', $parts);
        self::assertSame('image/png', $parts['2']->fullType());

        $disposition = $parts['2']->headers->get('Content-Disposition');
        self::assertNotNull($disposition);
        self::assertTrue($disposition->isInline());
        self::assertSame('Image_2026-10-16_06-44-30.png', $disposition->filename());
    }

    /** RFC 3501 §6.4.5: Nested message children use X.1, X.2; X.0 containers are Horde-only. */
    public function testBodyStructureIncludesAttachedRfc822MessageParts(): void
    {
        $plain = '("text" "plain" NIL NIL NIL "7bit" 100 10)';
        $html = '("text" "html" NIL NIL NIL "7bit" 200 20)';
        $alternative = '(' . $plain . ' ' . $html . ' "alternative")';
        $nestedMessage = '("message" "rfc822" NIL NIL NIL "7bit" 300 NIL '
            . $alternative . ' 30)';
        $embeddedMixed = '(' . $plain . ' ' . $nestedMessage . ' "mixed")';

        $messagePart = static fn(string $embedded): string
            => '("message" "rfc822" NIL NIL NIL "7bit" 500 NIL '
            . $embedded . ' 50)';

        $parts = [
            $alternative,
            $plain,
            $html,
            $messagePart($embeddedMixed),
            $messagePart($alternative),
            $messagePart($embeddedMixed),
            $plain,
            $messagePart($alternative),
        ];
        $bodyStructure = '(' . implode(' ', $parts) . ' "mixed")';
        $result = $this->parse(
            '* 1 FETCH (BODYSTRUCTURE ' . $bodyStructure . ')',
            (new ImapFetchQuery())->structure(),
        );

        $partTypes = [];
        foreach ($result->getParts() as $id => $part) {
            $partTypes[$id] = $part->fullType();
        }

        self::assertSame(
            [
                '1' => 'multipart/alternative',
                '1.1' => 'text/plain',
                '1.2' => 'text/html',
                '2' => 'text/plain',
                '3' => 'text/html',
                '4' => 'message/rfc822',
                '4.1' => 'text/plain',
                '4.2' => 'message/rfc822',
                '4.2.1' => 'text/plain',
                '4.2.2' => 'text/html',
                '5' => 'message/rfc822',
                '5.1' => 'text/plain',
                '5.2' => 'text/html',
                '6' => 'message/rfc822',
                '6.1' => 'text/plain',
                '6.2' => 'message/rfc822',
                '6.2.1' => 'text/plain',
                '6.2.2' => 'text/html',
                '7' => 'text/plain',
                '8' => 'message/rfc822',
                '8.1' => 'text/plain',
                '8.2' => 'text/html',
            ],
            $partTypes,
        );
    }

    /** RFC 3501 §6.4.5 defines child addresses. §9 excludes Horde's synthetic X.0 from wire sections. */
    public function testBodyStructurePartNumbersFromIssue57(): void
    {
        $plain = '("text" "plain" NIL NIL NIL "7bit" 100 10)';
        $html = '("text" "html" NIL NIL NIL "7bit" 200 20)';
        $image = '("image" "png" NIL NIL NIL "base64" 100)';
        $pdf = '("application" "pdf" NIL NIL NIL "base64" 100)';
        $alternative = '(' . $plain . ' ' . $html . ' "alternative")';
        $related = static fn(int $images): string
            => '(' . $alternative . str_repeat(' ' . $image, $images) . ' "related")';
        $message = static fn(int $images, int $attachments): string
            => '("message" "rfc822" NIL NIL NIL "7bit" 1000 NIL ('
            . $related($images) . str_repeat(' ' . $pdf, $attachments) . ' "mixed") 100)';
        $bodyStructure = '(' . implode(' ', [
            $related(2),
            $pdf,
            '("application" "octet-stream" NIL NIL NIL "base64" 100)',
            $message(2, 3),
            $message(4, 3),
            $message(4, 3),
            $pdf,
            $message(2, 4),
        ]) . ' "mixed")';
        $result = $this->parse(
            '* 5 FETCH (UID 5 BODYSTRUCTURE ' . $bodyStructure . ')',
            (new ImapFetchQuery())->structure(),
        );

        $ids = [];
        foreach ($result->getPartsH5() as $id => $part) {
            $ids[] = (string) $id;
        }

        self::assertSame([
            '1', '1.1', '1.1.1', '1.1.2', '1.2', '1.3', '2', '3',
            '4', '4.0', '4.1', '4.1.1', '4.1.1.1', '4.1.1.2',
            '4.1.2', '4.1.3', '4.2', '4.3', '4.4',
            '5', '5.0', '5.1', '5.1.1', '5.1.1.1', '5.1.1.2',
            '5.1.2', '5.1.3', '5.1.4', '5.1.5', '5.2', '5.3', '5.4',
            '6', '6.0', '6.1', '6.1.1', '6.1.1.1', '6.1.1.2',
            '6.1.2', '6.1.3', '6.1.4', '6.1.5', '6.2', '6.3', '6.4',
            '7',
            '8', '8.0', '8.1', '8.1.1', '8.1.1.1', '8.1.1.2',
            '8.1.2', '8.1.3', '8.2', '8.3', '8.4', '8.5',
        ], $ids);

        $wireIds = [];
        foreach ($result->getParts() as $id => $part) {
            $wireIds[] = (string) $id;
        }
        self::assertSame(
            array_values(array_filter($ids, static fn(string $id): bool => !str_ends_with($id, '.0'))),
            $wireIds,
        );
    }

    public function testIssue57AdapterTraversalPreservesEmbeddedMessagePartNumbers(): void
    {
        $plain = '("text" "plain" NIL NIL NIL "7bit" 100 10)';
        $html = '("text" "html" NIL NIL NIL "7bit" 200 20)';
        $alternative = '(' . $plain . ' ' . $html . ' "alternative")';
        $related = '(' . $alternative . ' "related")';
        $embedded = '(' . $related . ' "mixed")';
        $message = '("message" "rfc822" NIL NIL NIL "7bit" 500 NIL '
            . $embedded . ' 50)';
        $bodyStructure = '(' . str_repeat($plain . ' ', 3) . $message . ' ' . $plain . ' "mixed")';
        $result = $this->parse(
            '* 1 FETCH (BODYSTRUCTURE ' . $bodyStructure . ')',
            (new ImapFetchQuery())->structure(),
        );
        $structure = $result->getStructure();
        $includeSelf = $structure->iterate()->count() <= 1;
        $partTypes = [];

        foreach ($structure->iterate($includeSelf) as $id => $part) {
            $partTypes[$id] = $part->fullType();
        }

        self::assertSame([
            '1' => 'text/plain',
            '2' => 'text/plain',
            '3' => 'text/plain',
            '4' => 'message/rfc822',
            '4.0' => 'multipart/mixed',
            '4.1' => 'multipart/related',
            '4.1.1' => 'multipart/alternative',
            '4.1.1.1' => 'text/plain',
            '4.1.1.2' => 'text/html',
            '5' => 'text/plain',
        ], $partTypes);
    }

    /** RFC 3501 §6.4.5: An attached single-part message's body is addressed as X.1. */
    public function testAttachedSinglePartMessageKeepsItsSectionNumber(): void
    {
        $plain = '("text" "plain" NIL NIL NIL "7bit" 100 10)';
        $message = '("message" "rfc822" NIL NIL NIL "7bit" 500 NIL '
            . $plain . ' 50)';
        $bodyStructure = '(' . str_repeat($plain . ' ', 9) . $message . ' "mixed")';
        $result = $this->parse(
            '* 1 FETCH (BODYSTRUCTURE ' . $bodyStructure . ')',
            (new ImapFetchQuery())->structure(),
        );

        $parts = iterator_to_array($result->getParts());
        self::assertCount(11, $parts);
        self::assertSame('message/rfc822', $parts['10']->fullType());
        self::assertArrayHasKey('10.1', $parts);
        self::assertSame('text/plain', $parts['10.1']->fullType());
        self::assertSame(
            $result->getStructure()->children[9]->children[0],
            $parts['10.1'],
        );
    }

    /** RFC 3501 §6.4.5: A top-level message/rfc822 is section 1; body children use 1.1, 1.2. */
    public function testTopLevelRfc822MessageUsesEmbeddedBodySectionNumbers(): void
    {
        $bodyStructure = '("message" "rfc822" NIL NIL NIL "7bit" 500 NIL '
            . '(("text" "plain" NIL NIL NIL "7bit" 100 10) '
            . '("text" "html" NIL NIL NIL "7bit" 200 20) "alternative") 50)';
        $result = $this->parse(
            '* 1 FETCH (BODYSTRUCTURE ' . $bodyStructure . ')',
            (new ImapFetchQuery())->structure(),
        );

        $parts = [];
        foreach ($result->getParts() as $id => $part) {
            $parts[$id] = $part->fullType();
        }

        self::assertSame([
            '1' => 'message/rfc822',
            '1.1' => 'text/plain',
            '1.2' => 'text/html',
        ], $parts);
    }

    public function testBareBodyIsTreatedAsBodyStructure(): void
    {
        $result = $this->parse(
            '* 1 FETCH (BODY ("text" "plain" NIL NIL NIL "7bit" 10 1))',
            (new ImapFetchQuery())->structure(),
        );

        self::assertSame('text/plain', $result->getStructure()->fullType());
    }

    public function testWholeMessageBodySection(): void
    {
        $body = "Subject: hi\r\n\r\nHello";
        $line = '* 1 FETCH (BODY[] {' . strlen($body) . "}\r\n" . $body . ')';
        $result = $this->parse($line);

        self::assertSame($body, (string) $result->getFullMsg());
    }

    public function testHeaderTextSection(): void
    {
        $header = "Subject: hi\r\n";
        $line = '* 1 FETCH (BODY[HEADER] {' . strlen($header) . "}\r\n" . $header . ')';
        $result = $this->parse($line);

        self::assertSame($header, (string) $result->getHeaderText());
    }

    public function testPartTextAndMimeSections(): void
    {
        $line = '* 1 FETCH (BODY[1.TEXT] "text body" BODY[1.MIME] "Content-Type: text/plain")';
        $result = $this->parse($line);

        self::assertSame('text body', (string) $result->getBodyText('1'));
        self::assertSame('Content-Type: text/plain', (string) $result->getMimeHeader('1'));
    }

    public function testRawBodyPartSection(): void
    {
        $result = $this->parse('* 1 FETCH (BODY[2] "raw part")');

        self::assertSame('raw part', (string) $result->getBodyPart('2'));
    }

    public function testPartialOffsetSuffixIsStrippedFromSection(): void
    {
        $result = $this->parse('* 1 FETCH (BODY[1]<0> "partial")');

        self::assertSame('partial', (string) $result->getBodyPart('1'));
    }

    #[DataProvider('sectionWithoutClosingBracketProvider')]
    public function testSectionWithoutClosingBracketIsIgnored(string $item): void
    {
        $result = $this->parse('* 1 FETCH (' . $item . ' BODY[2] "WORLD" UID 5)');

        self::assertSame('', (string) $result->getFullMsg());
        self::assertSame('', (string) $result->getBodyPart('1'));
        self::assertNull($result->getBodyPartSize('1'));
        // A missing ']' used to collapse the section id to '', so the
        // payload was stored under the empty key rather than under part 1.
        self::assertSame('', (string) $result->getBodyPart(''));
        self::assertNull($result->getBinaryBodyPart(''));
        self::assertNull($result->getBodyPartSize(''));
        self::assertSame('WORLD', (string) $result->getBodyPart('2'));
        self::assertSame(5, $result->getUid());
    }

    public static function sectionWithoutClosingBracketProvider(): array
    {
        return [
            ['BODY[1 "HELLO"'],
            ['BINARY[1 "HELLO"'],
            ['BINARY.SIZE[1 5'],
        ];
    }

    #[DataProvider('headerFieldsNameProvider')]
    public function testHeaderFieldsMapBackToCallerLabel(string $name): void
    {
        $query = (new ImapFetchQuery())->headers('std', ['From', 'To']);
        $headerText = "From: a@b\r\nTo: c@d\r\n";
        $line = '* 1 FETCH (' . $name . ' {'
            . strlen($headerText) . "}\r\n" . $headerText . ')';
        $result = $this->parse($line, $query);

        $headers = $result->getHeaders('std');
        self::assertSame('a@b', $headers->get('From')->value());
        self::assertSame('c@d', $headers->get('To')->value());
    }

    public static function headerFieldsNameProvider(): array
    {
        return [
            ['BODY[HEADER.FIELDS (FROM TO)]'],
            ['body[header.fields (From To)]'],
        ];
    }

    public function testRfc822AliasesResolveToBodyEquivalents(): void
    {
        $line = '* 1 FETCH (RFC822.HEADER "Subject: x" RFC822.TEXT "body" RFC822 "whole")';
        $result = $this->parse($line);

        self::assertSame('Subject: x', (string) $result->getHeaderText());
        self::assertSame('body', (string) $result->getBodyText());
        self::assertSame('whole', (string) $result->getFullMsg());
    }

    public function testUnknownItemsAreIgnored(): void
    {
        $result = $this->parse('* 1 FETCH (UID 9 XSOMETHING "ignored" FLAGS (\Seen))');

        self::assertSame(9, $result->getUid());
        self::assertSame(['\Seen'], $result->getFlags());
    }

    public function testMultipleItemsInOneResponse(): void
    {
        $line = '* 3 FETCH (UID 100 FLAGS (\Seen) RFC822.SIZE 42 INTERNALDATE "17-Jul-1996 02:44:25 -0700")';
        $result = $this->parse($line);

        self::assertSame(100, $result->getUid());
        self::assertSame(['\Seen'], $result->getFlags());
        self::assertSame(42, $result->getSize());
        self::assertSame('1996-07-17', $result->getImapDate()->format('Y-m-d'));
    }
}
