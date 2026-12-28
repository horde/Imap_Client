<?php

declare(strict_types=1);

/**
 * Copyright 2011-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @copyright  2011-2026 The Horde Project
 * @license    http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Imap\Client\Test\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Horde\Imap\Client\Test\Stub\Connection;
use Horde\Imap\Client\Test\Stub\Socket;
use Horde_Imap_Client_Data_Thread;
use Horde_Imap_Client_Exception_ServerResponse;
use Horde_Imap_Client_Fetch_Results;
use Horde_Imap_Client_Ids;

/**
 * Tests for the IMAP Socket driver.
 *
 * @author     Michael Slusarz <slusarz@horde.org>
 * @copyright  2011-2026 The Horde Project
 * @license    http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
#[CoversNothing]
class SocketTest extends TestCase
{
    public $test_ob;

    public function setUp(): void
    {
        $this->test_ob = new Socket([
            'password' => 'foo',
            'username' => 'bar',
        ]);
    }

    public function tearDown(): void
    {
        unset($this->test_ob);
    }

    public function testIdWithoutUntaggedResponse()
    {
        $this->test_ob->setConnection(new Connection([
            '* CAPABILITY IMAP4rev1 ID',
            '1 OK CAPABILITY completed.',
            '2 OK ID completed.',
        ]));

        $this->assertSame([], $this->test_ob->getID());
    }

    public function testRefusedLanguageAfterLogin()
    {
        $socket = $this->test_ob;
        $socket->setParam('lang', ['de']);
        $connection = new Connection([
            '* CAPABILITY IMAP4rev1 LANGUAGE',
            '1 OK CAPABILITY completed.',
            '2 OK [CAPABILITY IMAP4rev1 LANGUAGE] Logged in.',
            '3 NO Unsupported language.',
            '4 OK NOOP completed.',
        ]);
        $socket->setConnection($connection);
        $socket->login();
        $socket->noop();
        $this->assertSame(
            ['1 CAPABILITY', '2 LOGIN bar foo', '3 LANGUAGE de', '4 NOOP'],
            $connection->written
        );
        $this->assertNull($socket->getLanguage());
    }

    public function testInvalidLanguageAfterLogin()
    {
        $socket = $this->test_ob;
        $socket->setParam('lang', ['de']);
        $socket->setConnection(new Connection([
            '* CAPABILITY IMAP4rev1 LANGUAGE',
            '1 OK CAPABILITY completed.',
            '2 OK [CAPABILITY IMAP4rev1 LANGUAGE] Logged in.',
            '3 BAD Invalid arguments.',
            '4 OK NOOP completed.',
        ]));
        $socket->login();

        $this->expectException(Horde_Imap_Client_Exception_ServerResponse::class);
        $socket->noop();
    }

    public function testSimpleThreadParse()
    {
        $data = '* THREAD (1)';
        $thread = $this->test_ob->getThreadSort($data);

        $this->assertInstanceOf(Horde_Imap_Client_Data_Thread::class, $thread);

        $list = $thread->messageList();
        $this->assertInstanceOf(Horde_Imap_Client_Ids::class, $list);
        $this->assertEquals(
            [1],
            $list->ids
        );

        $this->assertEquals(
            1,
            count($thread)
        );

        $this->assertEquals(
            [1],
            unserialize(serialize($list))->ids
        );

        $thread_list = $thread->getThread(1);

        $this->assertEquals(
            1,
            count($thread_list)
        );
        $this->assertTrue(is_object($thread_list[1]));
        $this->assertTrue(is_null($thread_list[1]->base));
        $this->assertTrue($thread_list[1]->last);
        $this->assertEquals(
            0,
            $thread_list[1]->level
        );

        $thread_list = $thread->getThread(2);
        $this->assertTrue(empty($thread_list));
    }

    public function testComplexThreadParse()
    {
        $data = '* THREAD ((1)(2)(3)(4 (5)(6))(7 8)(9)(10 (11 12)(13 (14 (15)))))(16 17)';
        $thread = $this->test_ob->getThreadSort($data);

        $list = $thread->messageList();
        $this->assertInstanceOf(Horde_Imap_Client_Ids::class, $list);
        $this->assertEquals(
            range(1, 17),
            $list->ids
        );

        $this->assertEquals(
            range(1, 17),
            unserialize(serialize($list))->ids
        );

        $thread_list = $thread->getThread(16);
        $this->assertTrue(!empty($thread_list));

        $thread_list = $thread->getThread(18);
        $this->assertTrue(empty($thread_list));

        $thread_list = $thread->getThread(10);
        $this->assertEquals(
            15,
            count($thread_list)
        );

        foreach ([1, 2, 3, 4, 5, 7, 9, 11] as $k) {
            $this->assertFalse($thread_list[$k]->last);
        }
        foreach ([6, 8, 10, 12, 13, 14, 15] as $k) {
            $this->assertTrue($thread_list[$k]->last);
        }

        foreach (range(1, 15) as $k) {
            $this->assertEquals(
                1,
                $thread_list[$k]->base
            );
        }

        foreach ([1, 2, 3, 4, 7, 9, 10] as $k) {
            $this->assertEquals(
                0,
                $thread_list[$k]->level
            );
        }
        foreach ([5, 6, 8, 11, 13] as $k) {
            $this->assertEquals(
                1,
                $thread_list[$k]->level
            );
        }
        foreach ([12, 14] as $k) {
            $this->assertEquals(
                2,
                $thread_list[$k]->level
            );
        }
        foreach ([15] as $k) {
            $this->assertEquals(
                3,
                $thread_list[$k]->level
            );
        }
    }

    public function testBug11450()
    {
        $data = '* NAMESPACE (("INBOX." ".")) (("user." ".")) (("" "."))';

        $this->assertEquals(
            3,
            count($this->test_ob->parseNamespace($data))
        );
    }

    public function testNamespaceParsing()
    {
        $data = '* NAMESPACE (("" "/")) NIL NIL';

        $this->assertEquals(
            1,
            count($this->test_ob->parseNamespace($data))
        );
    }

    public function testLargeEnvelopeData()
    {
        $test = '* 1 FETCH (ENVELOPE ("Fri, 28 Sep 2012 17:09:32 -0700" {10000}'
            . str_repeat('F', 10000)
            . ' ((NIL NIL "foo" "example.com")) ((NIL NIL "foo" "example.com")) ((NIL NIL "foo" "example.com")) ('
            . str_repeat('(NIL NIL "bar" "example.com")', 50000)
            . ') NIL NIL NIL "<123@example.com>"))';

        $this->test_ob->setParam('envelope_addrs', 1000);
        $this->test_ob->setParam('envelope_string', 2000);

        $env = $this->test_ob->parseFetch($test)->fetch->first()->getEnvelope();

        $this->assertEquals(
            1000,
            count($env->to)
        );
        $this->assertEquals(
            2000,
            strlen($env->subject)
        );
    }

    public function testUntaggedResponseAlert()
    {
        // Bug #11453
        $test = '* NO [ALERT] Foo Bar';

        $this->test_ob->doResponseCode($test);

        $alerts = $this->test_ob->alerts();

        $this->assertEquals(
            1,
            count($alerts)
        );

        $this->assertEquals(
            'Foo Bar',
            reset($alerts)
        );
    }

    public function testBug11899()
    {
        $test = '* 1 FETCH (ENVELOPE (NIL "Standard Subject" (("Test User" NIL "tester" "domain.tld")) (("Test User" NIL "tester" "domain.tld")) (("Test User" NIL "tester" "domain.tld")) ('
            . str_repeat('("=?windows-1252?Q?=95Test_User?=" NIL "tester" "domain.tld")', 135)
            . ') NIL NIL NIL "<id@mail.gmail.com>"))';

        $env = $this->test_ob->parseFetch($test)->fetch->first()->getEnvelope();

        $this->assertEquals(
            135,
            count($env->to)
        );
    }

    public function testBug11907()
    {
        $test = '* 1 FETCH (BODYSTRUCTURE (((("text" "plain" ("charset" "iso-8859-1") NIL NIL "quoted-printable" 2456 153 NIL NIL NIL)("text" "html" ("charset" "iso-8859-1") NIL NIL "quoted-printable" 21256 392 NIL NIL NIL) "alternative" ("boundary" "----=_NextPart_002_0022_01CDDD09.86926E40") NIL NIL)("image" "jpeg" ("name" "image001.jpg") "<image001.jpg@01CDDD08.173EC940>" NIL "base64" 7658 NIL NIL NIL) "related" ("boundary" "----=_NextPart_001_0021_01CDDD09.86926E40") NIL NIL)("application" "vnd.openxmlformats-officedocument.spreadsheetml.sheet" ("name" "C&C S.A.S.xlsx") NIL NIL "base64" 26184 NIL ("attachment" ("filename" "C&C S.A.S.xlsx")) NIL) "mixed" ("boundary" "----=_NextPart_000_0020_01CDDD09.86926E40") NIL "es-co"))';

        $parse = $this->test_ob->parseFetch($test)->fetch->first()->getStructure();

        $this->assertEquals(
            'multipart/mixed',
            $parse->getType()
        );
    }

    public function testBug11946()
    {
        $test = [
            '* 1 FETCH (FLAGS (\Seen \Flagged))',
            '* 1 FETCH (UID 9)',
        ];

        $res = new Horde_Imap_Client_Fetch_Results();

        $this->test_ob->parseFetch($test[0], ['results' => $res]);
        $this->test_ob->parseFetch($test[1], ['results' => $res]);

        $this->assertEquals(
            ['\seen', '\flagged'],
            $res->first()->getFlags()
        );

        $this->assertEquals(
            9,
            $res->first()->getUid()
        );

        $test[1] = '* 1 FETCH (UID 9 FLAGS (\Seen \Flagged))';

        $res = new Horde_Imap_Client_Fetch_Results();

        $this->test_ob->parseFetch($test[0], ['results' => $res]);
        $this->test_ob->parseFetch($test[1], ['results' => $res]);

        $this->assertEquals(
            ['\seen', '\flagged'],
            $res->first()->getFlags()
        );
    }

    /* See RFC 5162 (Errata #1807) - QRESYNC/CONDSTORE has design flaw where
     * it is allowable to send FETCH responses with MODSEQ/FLAGS but without
     * UID. This makes the responses practically useless. This has been
     * fixed in RFC 7162. */
    public function testModseqFlagsWithoutUid()
    {
        $test = '* 1 FETCH (UID 2 MODSEQ (5) FLAGS (\Seen \Flagged))';

        $this->assertEquals(
            0,
            count($this->test_ob->parseFetch($test)->data['modseqs_nouid'])
        );

        $test = '* 1 FETCH (MODSEQ (5) FLAGS (\Seen \Flagged))';

        $this->assertEquals(
            1,
            count($this->test_ob->parseFetch($test)->data['modseqs_nouid'])
        );
    }

    public function testBug11994()
    {
        $test = '* ACL INBOX foo lrswipcda cyrus lripcda';
        $parsed = $this->test_ob->parseAcl($test);

        $this->assertEquals(
            2,
            count($parsed)
        );

        $this->assertTrue($parsed['foo']['s']);
        $this->assertFalse($parsed['cyrus']['s']);

        $test = '* MYRIGHTS INBOX lrwipkxtecda';
        $parsed = $this->test_ob->parseMyACLRights($test);

        $this->assertTrue($parsed['l']);
        $this->assertFalse($parsed['s']);

        $test = '* LISTRIGHTS INBOX foo lkxca r s w i p t e d 0 1 3 4 5 6';
        $parsed = $this->test_ob->parseListRights($test);

        $this->assertNotNull($parsed['l']);
        $this->assertNull($parsed['2']);
    }

    public function testBug12190()
    {
        $test = '* 1 FETCH (BODYSTRUCTURE ((("TEXT" "PLAIN" ("CHARSET" "us-ascii") NIL NIL "QUOTED-PRINTABLE" 1112 52 NIL NIL NIL)("TEXT" "HTML" ("CHARSET" "us-ascii") NIL NIL "QUOTED-PRINTABLE" 8149 194 NIL NIL NIL) "ALTERNATIVE" ("BOUNDARY" "_000_8F9CBFD3A05011448603998C351D400CD1D065P3PWEX2MB009ex2se_") NIL NIL)("MESSAGE" "RFC822" NIL NIL NIL "7BIT" 1290 NIL ("ATTACHMENT" ("CREATION-DATE" "Fri, 09 Nov 2012 18:16:04 GMT" "MODIFICATION-DATE" "Fri, 09 Nov 2012 18:16:04 GMT")) NIL) "MIXED" ("BOUNDARY" "_004_8F9CBFD3A05011448603998C351D400CD1D065P3PWEX2MB009ex2se_") NIL NIL))';
        $parse = $this->test_ob->parseFetch($test)->fetch->first()->getStructure();

        $this->assertEquals(
            'multipart/mixed',
            $parse->getType()
        );
        $this->assertEquals(
            'multipart/alternative',
            $parse->getPart('1')->getType()
        );
        $this->assertEquals(
            'message/rfc822',
            $parse->getPart('2')->getType()
        );
    }

    public function testParseEnvelopeBlankSubject()
    {
        $test = '* 1 FETCH (ENVELOPE (NIL "" (("Test User" NIL "tester" "domain.tld")) (("Test User" NIL "tester" "domain.tld")) (("Test User" NIL "tester" "domain.tld")) ((NIL NIL "foo" "example.com")) NIL NIL NIL "<id@example.com>"))';

        $env = $this->test_ob->parseFetch($test)->fetch->first()->getEnvelope();

        $this->assertNotNull($env->to);
    }

    #[DataProvider('fetchSectionWithoutClosingBracketProvider')]
    public function testFetchSectionWithoutClosingBracketIsIgnored($item)
    {
        $fetch = $this->test_ob->parseFetch(
            '* 1 FETCH (' . $item . ' BODY[2] "WORLD")'
        )->fetch->first();

        $this->assertSame('', $fetch->getFullMsg());
        $this->assertSame('', $fetch->getBodyPart('1'));
        $this->assertNull($fetch->getBodyPartSize('1'));
        /* A missing ']' used to collapse the section id to the empty
         * string, so BINARY / BINARY.SIZE stored the payload under ''. */
        $this->assertSame('', $fetch->getBodyPart(''));
        $this->assertNull($fetch->getBodyPartSize(''));
        $this->assertSame('WORLD', $fetch->getBodyPart('2'));
    }

    public static function fetchSectionWithoutClosingBracketProvider(): array
    {
        return [
            ['BODY[1 {5}HELLO'],
            ['BINARY[1 {5}HELLO'],
            ['BINARY.SIZE[1 5'],
        ];
    }

    public function testFetchItemAfterUnknownItemWithBracket()
    {
        $fetch = $this->test_ob->parseFetch(
            '* 1 FETCH (X-UNKNOWN "a [b" UID 5)'
        )->fetch->first();

        $this->assertSame(5, $fetch->getUid());
    }

    public function testFetchSections()
    {
        $fetch = $this->test_ob->parseFetch(
            '* 1 FETCH (BODY[1]<0> "HELLO" BINARY[2] "WORLD" BINARY.SIZE[2] 5)'
        )->fetch->first();

        $this->assertSame('HELLO', $fetch->getBodyPart('1'));
        $this->assertSame('WORLD', $fetch->getBodyPart('2'));
        $this->assertSame(5, $fetch->getBodyPartSize('2'));
    }

    public function testVanishedCommand()
    {
        // 200 non-consecutive 4-digit UIDs, fits in one 2000-octet command.
        $ids = new Horde_Imap_Client_Ids(range(1001, 1399, 2));
        $pipeline = $this->test_ob->doVanishedPipeline(12345, $ids);

        $this->assertCount(1, $pipeline);
    }

    public function testVanishedCommandChunks()
    {
        // 500 non-consecutive 4-digit UIDs, exceeds the 2000-octet limit.
        $ids = new Horde_Imap_Client_Ids(range(1001, 1999, 2));
        $pipeline = $this->test_ob->doVanishedPipeline(12345, $ids);

        $this->assertGreaterThan(1, count($pipeline));
    }

}
