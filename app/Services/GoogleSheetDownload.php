<?php

namespace App\Services;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class GoogleSheetDownload
{
    private const MAX_BYTES = 1_048_576;

    public function read(string $url): string
    {
        // Rebuild the URL from the spreadsheet and tab IDs. Never forward supplied
        // query strings, credentials or arbitrary redirect destinations.
        if (! preg_match('~\Ahttps://docs\.google\.com/spreadsheets/(?:u/\d+/)?d/([A-Za-z0-9_-]{10,200})(?:/(?:edit|view|preview|export|copy)?)?(?:[?#]\S*)?\z~D', $url, $matches)) {
            throw ValidationException::withMessages(['sheet' => 'Paste a Google Sheets tab link, copied cells or a CSV file.']);
        }
        $target = 'https://docs.google.com/spreadsheets/d/'.$matches[1].'/export?format=csv';
        if (preg_match_all('/[?#&]gid=([^&#]*)/', $url, $tabs)) {
            $gid = end($tabs[1]);
            if (! preg_match('/^\d{1,12}$/D', $gid)) {
                throw ValidationException::withMessages(['sheet' => 'Copy the link from the expense tab and try again.']);
            }
            $target .= '&gid='.$gid;
        }

        $request = Http::withoutRedirecting()->connectTimeout(4)->timeout(12)->withOptions([
            'on_headers' => static function (ResponseInterface $response): void {
                if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                    throw new RuntimeException('Spreadsheet exceeds the download limit.');
                }
            },
        ]);
        try {
            $response = $request->get($target);
            if ($response->redirect()) {
                $location = $response->header('Location');
                if (! preg_match('~\Ahttps://[a-zA-Z0-9-]+\.googleusercontent\.com/[^\s\\\\]*\z~D', $location)) {
                    throw $this->unavailable();
                }
                $response = $request->get($location);
            }
        } catch (ConnectionException|TransferException) {
            throw $this->unavailable();
        }

        if (! $response->ok() || ! str_starts_with(strtolower($response->header('Content-Type')), 'text/csv')) {
            throw $this->unavailable();
        }
        $csv = stream_get_contents($response->resource(), self::MAX_BYTES + 1);
        if ($csv === false) {
            throw $this->unavailable();
        }
        if (strlen($csv) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['sheet' => 'Copy a smaller range of rows, up to 1 MB at a time.']);
        }

        return $csv;
    }

    private function unavailable(): ValidationException
    {
        return ValidationException::withMessages([
            'sheet' => 'This tab could not be read by link. Keep the sheet private and paste the cells including the header, or choose its CSV file.',
        ]);
    }
}
