<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace ImageUploader\Test\TestCase\Controller;

use Api\Error\Exception\GenericApiException;
use Authentication\Authenticator\UnauthenticatedException;
use Cake\Core\Configure;
use Cake\Core\Plugin;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\ORM\TableRegistry;
use ImageUploader\Model\Table\UploadsTable;
use Laminas\Diactoros\UploadedFile;
use Saito\Exception\SaitoForbiddenException;
use Saito\Test\IntegrationTestCase;

class UploadsControllerTest extends IntegrationTestCase
{
    public array $fixtures = [
        'app.Category',
        'app.Entry',
        'app.Setting',
        'app.User',
        'app.UserBlock',
        'app.UserIgnore',
        'app.UserRead',
        'app.UserOnline',
        'plugin.ImageUploader.Uploads',
    ];

    /**
     * @var string path to dummy file
     */
    private string $file;

    public function setUp(): void
    {
        parent::setUp();

        $this->file = TMP . 'my new-upload.png';
        $this->mockMediaFile($this->file);
    }

    public function tearDown(): void
    {
        if (file_exists($this->file)) {
            unlink($this->file);
        }
        unset($this->file);

        parent::tearDown();
    }

    public function testAddNotAuthorized()
    {
        $this->expectException(UnauthenticatedException::class);

        $this->post('api/v2/uploads', []);
    }

    public function testAddFailureUploadBelongsToDifferentUser()
    {
        $this->loginJwt(3);

        $this->expectException(SaitoForbiddenException::class);

        $this->upload($this->file, 1);
    }

    public function testAddFailureUserDoesNotExist()
    {
        $this->loginJwt(1);

        $this->expectException(RecordNotFoundException::class);

        $this->upload($this->file, 9999);
    }

    /**
     * png is successfully uploaded and converted to jpeg
     */
    public function testAddSuccess()
    {
        $this->loginJwt(1);

        $this->upload($this->file, 1);
        $response = json_decode((string)$this->_response->getBody(), true);

        $this->assertResponseCode(200);

        // The endpoint now always returns a `data` array (one entry per stored
        // file) so it can carry a multi-file batch.
        $this->assertWithinRange(
            time(),
            strtotime($response['data'][0]['attributes']['created']),
            3
        );
        unset($response['data'][0]['attributes']['created']);

        $this->assertGreaterThan(0, $response['data'][0]['attributes']['size']);
        unset($response['data'][0]['attributes']['size']);

        // The stored name is random — not derived from the name the file
        // had, which anybody could have computed — so it is read back rather
        // than predicted.
        $name = $response['data'][0]['attributes']['name'];
        $this->assertMatchesRegularExpression('/\A1_[0-9a-f]{32}\.jpg\z/', $name);
        $this->assertStringNotContainsString(
            substr(hash('sha256', 'my new-upload.png'), 32),
            $name,
            'the name still follows from the title',
        );

        $expected = [
            'data' => [
                [
                    'id' => 3,
                    'type' => 'uploads',
                    'attributes' => [
                        'id' => 3,
                        'mime' => 'image/jpeg',
                        'name' => $name,
                        'thumbnail_url' => 'http://localhost/api/v2/uploads/thumb/3?h=' . md5($name),
                        'title' => 'my new-upload.png',
                        'url' => 'http://localhost/useruploads/' . $name,
                    ],
                ],
            ],
        ];
        $this->assertEquals($expected, $response);

        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $upload = $Uploads->get(3);

        $this->assertSame($name, $upload->get('name'));
        $this->assertSame('image/jpeg', $upload->get('type'));
        $this->assertTrue(file_exists($upload->get('file')));
    }

    /**
     * Several files in one request are each stored and all returned.
     */
    public function testAddMultipleFilesAreAllStored()
    {
        $this->loginJwt(1);

        $second = TMP . 'my second-upload.png';
        $this->mockMediaFile($second);
        try {
            $this->uploadMany([$this->file, $second], 1);
        } finally {
            @unlink($second);
        }

        $this->assertResponseCode(200);
        $response = json_decode((string)$this->_response->getBody(), true);

        $this->assertCount(2, $response['data']);
        $this->assertArrayNotHasKey('errors', $response);

        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        // Two new rows on top of the two fixture uploads.
        $this->assertSame(4, $Uploads->find()->count());
    }

    /**
     * A file that fails in a batch is reported as an error while the valid
     * files are still stored — the batch is not aborted.
     */
    public function testAddPartialFailureStoresValidAndReportsError()
    {
        $this->loginJwt(1);

        // The stored name is derived from the client filename, so two files
        // with the same name collide: the second is rejected as a duplicate
        // while the first is stored.
        $duplicate = TMP . 'my new-upload.png';

        $this->uploadMany([$this->file, $duplicate], 1);

        $this->assertResponseCode(200);
        $response = json_decode((string)$this->_response->getBody(), true);

        $this->assertCount(1, $response['data']);
        $this->assertCount(1, $response['errors']);

        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $this->assertSame(3, $Uploads->find()->count());
    }

    /**
     * SVG uploads are rejected: they are served inline from our origin and can
     * carry executable script (stored XSS). The MIME whitelist must refuse them.
     */
    public function testAddSvgIsRejected()
    {
        $this->loginJwt(1);
        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $count = $Uploads->find()->count();

        $this->file = TMP . 'tmp_svg.svg';
        file_put_contents($this->file, '<?xml version="1.0" encoding="UTF-8" ?>
            <svg width="9" height="9" onload="alert(1)" style="background:red;"></svg>');

        // SVG is not in the MIME whitelist -> upload is refused, nothing stored.
        $this->expectException(GenericApiException::class);
        $this->upload($this->file);

        $this->assertEquals($count, $Uploads->find()->count());
    }

    /**
     * An image whose pixel resolution exceeds the configured cap is rejected
     * before anything decodes it (decompression-bomb guard). The cap is
     * lowered here so the test doesn't need to allocate a real multi-megapixel
     * bomb.
     */
    public function testAddImageExceedingPixelCapIsRejected()
    {
        $this->loginJwt(1);
        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $count = $Uploads->find()->count();

        $config = Configure::read('Saito.Settings.uploader');
        $original = $config->getMaxImagePixels();
        // A 10x10 image is 100 px; cap it below that.
        $config->setMaxImagePixels(50);

        $this->file = TMP . 'oversized.png';
        $im = imagecreatetruecolor(10, 10);
        imagepng($im, $this->file);
        imagedestroy($im);

        try {
            $this->expectException(GenericApiException::class);
            $this->upload($this->file, 1);
        } finally {
            $config->setMaxImagePixels($original);
            $this->assertEquals($count, $Uploads->find()->count());
        }
    }

    public function testAddMimeTypeConversion()
    {
        $this->loginJwt(1);

        $this->file = TMP . 'test.mp4';
        $fixturePath = Plugin::path('ImageUploader') . 'tests/Fixture/test-application-octo.mp4';
        copy($fixturePath, $this->file);
        $this->assertEquals('application/octet-stream', mime_content_type($this->file));

        $this->upload($this->file);

        $this->assertResponseOk();

        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $upload = $Uploads->get(3);
        $this->assertSame('test.mp4', $upload->get('title'));
        $this->assertSame('video/mp4', $upload->get('type'));
    }

    public function testRemoveExifData()
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('PHP exif extension not available');
        }

        $this->loginJwt(1);
        if (file_exists($this->file)) {
            unlink($this->file);
        }
        $this->file = TMP . 'tmp_exif.jpg';

        $fixturePath = Plugin::path('ImageUploader') . 'tests/Fixture/exif-with-location.jpg';
        copy($fixturePath, $this->file);

        $readExif = function (string $path) {
            //@codingStandardsIgnoreStart
            return @exif_read_data($path);
            //@codingStandardsIgnoreEnd
        };
        $exif = $readExif($this->file);
        $this->assertNotEmpty($exif['SectionsFound']);
        $this->assertStringContainsString('EXIF', $exif['SectionsFound']);
        $this->assertStringContainsString('IFD0', $exif['SectionsFound']);

        $this->upload($this->file);

        $response = json_decode((string)$this->_response->getBody(), true);

        $this->assertResponseCode(200);

        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $upload = $Uploads->find('all')->orderBy(['id' => 'DESC'])->first();

        $exif = $readExif($upload->get('file'));
        $this->assertStringNotContainsString('EXIF', $exif['SectionsFound']);
        $this->assertStringNotContainsString('IFD0', $exif['SectionsFound']);
    }

    public function testAddFailureMaxUploadsPerUser()
    {
        Configure::read('Saito.Settings.uploader')->setMaxNumberOfUploadsPerUser(1);
        $this->loginJwt(1);

        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $count = $Uploads->find()->count();

        $this->expectException(GenericApiException::class);
        // The message now names the remedy as well; the overlay where a member
        // meets this limit offers a delete control since 8.3.0.
        $this->expectExceptionMessage('Error: Reached the maximal number of 1 uploads.');

        $this->upload($this->file);

        $this->assertEquals($count, $Uploads->find()->count());
    }

    /**
     * The number of files says little about the space they take. With a
     * limit on the bytes, a member above it is refused and told the remedy.
     */
    public function testAddFailureMaxBytesPerUser()
    {
        // User 1 holds one upload of 1 MB in the fixture.
        Configure::read('Saito.Settings.uploader')->setMaxBytesPerUser('500kB');
        $this->loginJwt(1);
        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $count = $Uploads->find()->count();

        try {
            $this->upload($this->file);
            $this->fail('an upload above the space limit was accepted');
        } catch (GenericApiException $e) {
            $this->assertStringContainsString('Your uploads take more than', $e->getMessage());
        } finally {
            Configure::read('Saito.Settings.uploader')->setMaxBytesPerUser(null);
        }

        $this->assertEquals($count, $Uploads->find()->count());
    }

    /**
     * Below the limit the upload goes through, as it does without one.
     */
    public function testAddBelowMaxBytesPerUser()
    {
        Configure::read('Saito.Settings.uploader')->setMaxBytesPerUser('2MB');
        $this->loginJwt(1);
        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $count = $Uploads->find()->count();

        try {
            $this->upload($this->file);
        } finally {
            Configure::read('Saito.Settings.uploader')->setMaxBytesPerUser(null);
        }

        $this->assertResponseCode(200);
        $this->assertEquals($count + 1, $Uploads->find()->count());
    }

    public function testAddFailureMaxDocumentSize()
    {
        Configure::read('Saito.Settings.uploader')
            ->setMaxNumberOfUploadsPerUser(10)
            ->addType('image/png', 10);

        $this->loginJwt(1);

        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $count = $Uploads->find()->count();

        $this->expectException(GenericApiException::class);
        $this->expectExceptionMessage('Error: File size exceeds allowed limit of 10 Bytes.');

        $this->upload($this->file);

        $this->assertEquals($count, $Uploads->find()->count());
    }

    public function testAddFailureDoubleUpload()
    {
        $this->loginJwt(1);
        // Make sure to test a file that may get transformed on upload (e.g. PNG
        // to JEPG).
        $file = TMP . 'my new-upload.png';
        $this->mockMediaFile($file);
        $this->upload($file);

        $this->expectException(GenericApiException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('File with same name already uploaded');

        $this->loginJwt(1);
        $this->upload($file);

        if (file_exists($file)) {
            unlink($file);
        }
    }

    public function testAddFailureFilenameToLong()
    {
        $this->loginJwt(1);
        $max = UploadsTable::FILENAME_MAXLENGTH;
        $file = TMP . str_pad('', $max + 1, '0') . '.png';
        $this->mockMediaFile($file);

        $this->expectException(GenericApiException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage((string)$max);
        $this->upload($file);

        if (file_exists($file)) {
            unlink($file);
        }
    }

    public function testIndexNoAuthorization()
    {
        $this->expectException(UnauthenticatedException::class);

        $this->get('api/v2/uploads');
    }

    public function testIndexFailureUploadBelongsToDifferentUser()
    {
        $this->loginJwt(3);

        $this->expectException(SaitoForbiddenException::class);

        $this->get('api/v2/uploads/?id=1');
    }

    public function testIndexSuccess()
    {
        $this->loginJwt(3);

        $this->get('api/v2/uploads?id=3');

        $response = json_decode((string)$this->_response->getBody(), true);

        $this->assertResponseCode(200);

        $this->assertEquals(
            1526404380,
            strtotime($response['data'][0]['attributes']['created'])
        );
        unset($response['data'][0]['attributes']['created']);

        $expected = [
            'data' => [
                [
                    'id' => 2,
                    'type' => 'uploads',
                    'attributes' => [
                        'id' => 2,
                        'mime' => 'image/jpeg',
                        'name' => '3-another-upload.jpg',
                        'size' => 50000,
                        'thumbnail_url' => 'http://localhost/api/v2/uploads/thumb/2?h=be7ef71551c4245f82223d0c8e652eee',
                        'title' => '3-another-upload.jpg',
                        'url' => 'http://localhost/useruploads/3-another-upload.jpg',
                    ],
                ],
            ],
        ];
        $this->assertEquals($expected, $response);
    }

    public function testDeleteNoAuthorization()
    {
        $this->expectException(UnauthenticatedException::class);

        $this->delete('api/v2/uploads/1');
    }

    public function testDeleteFailureUploadBelongsToDifferentUser()
    {
        $this->loginJwt(3);

        $this->expectException(SaitoForbiddenException::class);

        $this->delete('api/v2/uploads/1');
    }

    public function testUploadDeleteFailureNotFound()
    {
        $this->loginJwt(1);
        $this->expectException(RecordNotFoundException::class);
        $this->delete('api/v2/uploads/9999');
    }

    public function testDeleteSuccess()
    {
        $this->loginJwt(1);
        $Uploads = TableRegistry::getTableLocator()->get('ImageUploader.Uploads');
        $upload = $Uploads->get(1);
        $this->assertNotEmpty($Uploads->get(1));
        $this->mockMediaFile($upload->get('file'));

        $this->delete('api/v2/uploads/1');

        $response = json_decode((string)$this->_response->getBody(), true);

        $this->assertResponseCode(204);

        $this->assertFalse($Uploads->exists(1));
    }

    /**
     * Sends a file to upload api
     *
     * @param string $filePath The file path to send
     * @param mixed $userId The user-ID to upload to
     */
    private function upload(string $filePath, $userId = 1)
    {
        // Deliver the upload the way the PSR-7 layer does for a real multipart
        // request: as an UploadedFileInterface object, not a raw array (raw
        // arrays are now rejected as forged uploads — see RequestUpload).
        $data = [
            'upload' => [
                0 => [
                    'file' => new UploadedFile(
                        $filePath,
                        filesize($filePath),
                        UPLOAD_ERR_OK,
                        pathinfo($filePath, PATHINFO_FILENAME) . '.' . pathinfo($filePath, PATHINFO_EXTENSION),
                        mime_content_type($filePath),
                    ),
                ],
            ],
        ];
        if ($userId) {
            $data['userId'] = (string)$userId;
        }
        $this->post('api/v2/uploads.json', $data);
    }

    /**
     * Post several files in one request as `upload[0..n][file]`.
     *
     * @param string[] $filePaths file paths to upload
     * @param int|null $userId owner id (omitted when null)
     * @return void
     */
    private function uploadMany(array $filePaths, ?int $userId = 1): void
    {
        $upload = [];
        foreach ($filePaths as $filePath) {
            $upload[] = [
                'file' => new UploadedFile(
                    $filePath,
                    filesize($filePath),
                    UPLOAD_ERR_OK,
                    pathinfo($filePath, PATHINFO_FILENAME) . '.' . pathinfo($filePath, PATHINFO_EXTENSION),
                    mime_content_type($filePath),
                ),
            ];
        }
        $data = ['upload' => $upload];
        if ($userId) {
            $data['userId'] = (string)$userId;
        }
        $this->post('api/v2/uploads.json', $data);
    }
}
