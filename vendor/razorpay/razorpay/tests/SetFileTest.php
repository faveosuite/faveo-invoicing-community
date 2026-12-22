<?php

namespace Razorpay\Tests;

use Razorpay\Api\Document;
use Razorpay\Api\Errors\BadRequestError;

class SetFileTest extends TestCase
{
    private $validFile;

    public function setUp(): void
    {
        parent::setUp();

        $this->validFile = tempnam(sys_get_temp_dir(), 'rzp_setfile_');
        file_put_contents($this->validFile, "%PDF-1.4\n");
    }

    public function tearDown(): void
    {
        if (is_string($this->validFile) && file_exists($this->validFile))
        {
            unlink($this->validFile);
        }

        parent::tearDown();
    }

    /**
     * Stream wrappers are what turn a file path into a network request or a
     * local file read. CURLFile accepts them without complaint, so setFile
     * must reject them before a CURLFile is ever built.
     */
    public static function streamWrapperPathProvider()
    {
        return array(
            'http'          => array('http://127.0.0.1:9/internal-probe'),
            'https'         => array('https://127.0.0.1:9/internal-probe'),
            'php filter'    => array('php://filter/read=convert.base64-encode/resource=/etc/passwd'),
            'php memory'    => array('php://memory'),
            'file scheme'   => array('file:///etc/passwd'),
            'data'          => array('data://text/plain;base64,AAAA'),
            'expect'        => array('expect://id'),
            'phar'          => array('phar:///tmp/does-not-exist.phar/x'),
            'ftp'           => array('ftp://127.0.0.1:9/x'),
        );
    }

    /**
     * @dataProvider streamWrapperPathProvider
     */
    public function testSetFileRejectsStreamWrapperPaths($path)
    {
        $this->expectException(BadRequestError::class);

        (new Document())->setFile(array('file' => $path));
    }

    /**
     * A path that does not exist cannot be uploaded, and on master it produces
     * a raw PHP warning plus a CURLFile that curl then fails on.
     */
    public function testSetFileRejectsNonexistentPath()
    {
        $this->expectException(BadRequestError::class);

        (new Document())->setFile(array('file' => '/tmp/rzp-setfile-does-not-exist-9f3a'));
    }

    /**
     * A directory is not a file. is_readable() alone would let it through.
     */
    public function testSetFileRejectsDirectory()
    {
        $this->expectException(BadRequestError::class);

        (new Document())->setFile(array('file' => sys_get_temp_dir()));
    }

    /**
     * Device nodes are readable but must never be uploaded.
     */
    public function testSetFileRejectsDeviceNode()
    {
        if (false === file_exists('/dev/zero'))
        {
            $this->markTestSkipped('/dev/zero not present on this platform');
        }

        $this->expectException(BadRequestError::class);

        (new Document())->setFile(array('file' => '/dev/zero'));
    }

    public function testSetFileRejectsNonStringPath()
    {
        $this->expectException(BadRequestError::class);

        // @var object A caller passing a pre-built CURLFile (or anything else).
        (new Document())->setFile(array('file' => new \stdClass()));
    }

    /**
     * A NUL byte makes realpath() throw a ValueError on PHP 8 rather than
     * return false, so it must be rejected before realpath is reached.
     */
    public function testSetFileRejectsNullByteInPath()
    {
        $this->expectException(BadRequestError::class);

        (new Document())->setFile(array(
            'file' => $this->validFile . "\0/etc/passwd",
        ));
    }

    /**
     * The path comes from the caller, so rejecting it is a client error.
     */
    public function testSetFileReportsClientErrorStatus()
    {
        try
        {
            (new Document())->setFile(array('file' => '/tmp/rzp-setfile-does-not-exist-9f3a'));
        }
        catch (BadRequestError $e)
        {
            $this->assertSame(400, $e->getHttpStatusCode());
            return;
        }

        $this->fail('Expected BadRequestError');
    }

    /**
     * The documented case: an absolute path to a local file the caller has.
     */
    public function testSetFileAcceptsReadableLocalFile()
    {
        $attributes = (new Document())->setFile(array(
            'file'    => $this->validFile,
            'purpose' => 'dispute_evidence',
        ));

        $this->assertInstanceOf(\CURLFile::class, $attributes['file']);

        // The resolved path is what reaches curl, so a path swapped between
        // the check and the upload cannot redirect it elsewhere.
        $this->assertSame(realpath($this->validFile), $attributes['file']->name);

        // Unrelated attributes are left untouched.
        $this->assertSame('dispute_evidence', $attributes['purpose']);
    }

    /**
     * Callers that pass no file at all must pass through untouched: the
     * account and stakeholder document endpoints reuse this helper.
     */
    public function testSetFileLeavesAttributesWithoutFileUntouched()
    {
        $input = array('purpose' => 'dispute_evidence');

        $this->assertSame($input, (new Document())->setFile($input));
    }

    /**
     * Pins a known limitation rather than a guarantee. The guard rejects
     * non-files and non-local paths, but it does not confine uploads to an
     * application directory: any readable file, including a system file, is
     * still accepted. Closing that needs a caller-supplied upload root, which
     * the SDK cannot infer. If this test starts failing, the limitation has
     * been closed and this test should become an assertion that it throws.
     */
    public function testSetFileStillAcceptsAnyReadableLocalFile()
    {
        $systemFile = '/etc/hosts';

        if (false === @is_readable($systemFile))
        {
            $this->markTestSkipped($systemFile . ' not readable on this platform');
        }

        $attributes = (new Document())->setFile(array('file' => $systemFile));

        $this->assertInstanceOf(\CURLFile::class, $attributes['file']);
        $this->assertSame(realpath($systemFile), $attributes['file']->name);
    }
}
