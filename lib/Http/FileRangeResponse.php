<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;

/**
 * Single-range streaming response for registered lesson media. Range support
 * is required for HTML5 audio/video seeking; multi-ranges are deliberately
 * rejected rather than concatenated incorrectly.
 */
final class FileRangeResponse extends Response implements ICallbackResponse
{
	/** @param resource|null $stream @param array{start:int,end:int}|null $range */
	public function __construct(
		private mixed $stream,
		private readonly int $fileSize,
		string $mime,
		string $etag,
		private readonly ?array $range,
		int $status,
	) {
		$headers = [
			'Content-Type' => $mime !== '' ? $mime : 'application/octet-stream',
			'Accept-Ranges' => 'bytes',
			'ETag' => '"' . trim($etag, '"') . '"',
			'Cache-Control' => 'private, max-age=0, must-revalidate',
			'X-Content-Type-Options' => 'nosniff',
		];
		if ($status === Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE) {
			$headers['Content-Range'] = 'bytes */' . $fileSize;
		} elseif ($range !== null) {
			$headers['Content-Range'] = sprintf('bytes %d-%d/%d', $range['start'], $range['end'], $fileSize);
			$headers['Content-Length'] = (string)($range['end'] - $range['start'] + 1);
		} else {
			$headers['Content-Length'] = (string)$fileSize;
		}
		parent::__construct($status, $headers);
	}

	/** @return array{start:int,end:int}|null|false null means no range, false means unsatisfiable/invalid */
	public static function parseRange(string $header, int $fileSize): array|null|false
	{
		$header = trim($header);
		if ($header === '') {
			return null;
		}
		if (!str_starts_with(strtolower($header), 'bytes=')) {
			return false;
		}
		$spec = trim(substr($header, 6));
		if ($spec === '' || str_contains($spec, ',')) {
			return false;
		}
		if (preg_match('/^(\d+)-(\d*)$/', $spec, $m)) {
			$start = (int)$m[1];
			$end = $m[2] !== '' ? (int)$m[2] : $fileSize - 1;
		} elseif (preg_match('/^-(\d+)$/', $spec, $m)) {
			$suffix = (int)$m[1];
			if ($suffix <= 0) {
				return false;
			}
			$start = max(0, $fileSize - $suffix);
			$end = $fileSize - 1;
		} else {
			return false;
		}
		if ($fileSize <= 0 || $start > $end || $start >= $fileSize) {
			return false;
		}
		return ['start' => $start, 'end' => min($end, $fileSize - 1)];
	}

	public function callback(IOutput $output): void
	{
		$output->setHttpResponseCode($this->getStatus());
		if (!is_resource($this->stream)) {
			return;
		}
		$start = $this->range['start'] ?? 0;
		$length = $this->range !== null ? $this->range['end'] - $this->range['start'] + 1 : $this->fileSize;
		if ($start > 0 && @fseek($this->stream, $start, SEEK_SET) !== 0) {
			$remainingSeek = $start;
			while ($remainingSeek > 0) {
				$chunk = fread($this->stream, min(8192, $remainingSeek));
				if ($chunk === false || $chunk === '') {
					break;
				}
				$remainingSeek -= strlen($chunk);
			}
		}
		$sent = 0;
		while ($sent < $length && !feof($this->stream)) {
			$chunk = fread($this->stream, min(8192, $length - $sent));
			if ($chunk === false || $chunk === '') {
				break;
			}
			echo $chunk;
			$sent += strlen($chunk);
		}
		fclose($this->stream);
		$this->stream = null;
	}
}
