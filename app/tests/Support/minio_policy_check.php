<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || getenv('MINIO_POLICY_CHECK') !== '1') {
    throw new RuntimeException('Only run explicitly against isolated test services.');
}
$disk = Illuminate\Support\Facades\Storage::disk('s3');
if (!$disk->put('reports/security-check.jsonl', "{}\n") || !$disk->exists('reports/security-check.jsonl')) {
    throw new RuntimeException('Required write or head denied');
}
$stream = $disk->readStream('reports/security-check.jsonl');
if (!is_resource($stream) || stream_get_contents($stream) !== "{}\n") {
    throw new RuntimeException('Required read denied');
}
fclose($stream);
if (!$disk->put('product-images/security-check.png', 'image-fixture') || !$disk->exists('product-images/security-check.png')) {
    throw new RuntimeException('Product image write or head denied');
}
$image = $disk->readStream('product-images/security-check.png');
if (!is_resource($image) || stream_get_contents($image) !== 'image-fixture') {
    throw new RuntimeException('Product image read denied');
}
fclose($image);
if (!$disk->delete('product-images/security-check.png') || $disk->exists('product-images/security-check.png')) {
    throw new RuntimeException('Product image delete denied');
}
$client = $disk->getClient();
$bucket = config('filesystems.disks.s3.bucket');
$multipartKey = 'reports/security-check-' . bin2hex(random_bytes(8)) . '.bin';
$multipart = $client->createMultipartUpload(['Bucket' => $bucket, 'Key' => $multipartKey]);
try {
    $part = $client->uploadPart([
        'Bucket' => $bucket,
        'Key' => $multipartKey,
        'UploadId' => $multipart['UploadId'],
        'PartNumber' => 1,
        'Body' => str_repeat('m', 5 * 1_024 * 1_024),
    ]);
    $client->completeMultipartUpload([
        'Bucket' => $bucket,
        'Key' => $multipartKey,
        'UploadId' => $multipart['UploadId'],
        'MultipartUpload' => ['Parts' => [['PartNumber' => 1, 'ETag' => $part['ETag']]]],
    ]);
} catch (Throwable $exception) {
    $client->abortMultipartUpload([
        'Bucket' => $bucket,
        'Key' => $multipartKey,
        'UploadId' => $multipart['UploadId'],
    ]);
    throw $exception;
}
$abortKey = 'product-images/security-abort-' . bin2hex(random_bytes(8)) . '.bin';
$abort = $client->createMultipartUpload(['Bucket' => $bucket, 'Key' => $abortKey]);
$client->abortMultipartUpload([
    'Bucket' => $bucket,
    'Key' => $abortKey,
    'UploadId' => $abort['UploadId'],
]);
if ($disk->put('outside-prefix.txt', 'denied')) {
    throw new RuntimeException('Write outside report prefix permitted');
}
if ($disk->delete('reports/security-check.jsonl')) {
    throw new RuntimeException('Delete unexpectedly permitted');
}
echo "PASS: report read/write and multipart upload; product-image read/write/delete/abort; report deletion and writes outside prefixes denied\n";
foreach (['reports/', 'product-images/'] as $prefix) {
    $client->listObjectsV2(['Bucket' => $bucket, 'Prefix' => $prefix, 'MaxKeys' => 1]);
}
foreach ([
    static fn () => $client->listBuckets(),
    static fn () => $client->listObjectsV2(['Bucket' => $bucket, 'Prefix' => 'outside/', 'MaxKeys' => 1]),
] as $operation) {
    try {
        $operation();
        throw new RuntimeException('Privileged storage operation unexpectedly permitted');
    } catch (Aws\S3\Exception\S3Exception $exception) {
        if ($exception->getStatusCode() !== 403) {
            throw $exception;
        }
    }
}
echo "PASS: bucket enumeration and listing outside prefix denied\n";
