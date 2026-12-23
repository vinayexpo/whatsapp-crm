<?php

namespace App\Services\Phonebook;

use App\Models\Contact;
use App\Models\PhonebookFolder;
use App\Models\PipelineStage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ContactImportService
{
    private const HEADER_MAP = [
        'name' => 'name',
        'channel' => 'channel',
        'handle' => 'handle',
        'phone' => 'phone',
        'email' => 'email',
    ];

    /**
     * @return array{created: int, attached: int, skipped: int, linked: int, duplicates: int, headers: list<string>, errors: array}
     */
    public function import(UploadedFile $file, ?PhonebookFolder $folder, array $options = [], bool $preview = false, ?int $companyId = null): array
    {
        [$headers, $rows] = $this->parseRows($file, $options);
        $companyId = $folder?->company_id ?? $companyId;
        $seen = [];
        $linked = 0;
        $duplicates = 0;

        $summary = ['created' => 0, 'attached' => 0, 'skipped' => 0, 'errors' => []];
        $defaultPipelineStageId = PipelineStage::query()
            ->where('company_id', $companyId)
            ->orderBy('position')
            ->value('id');

        foreach ($rows as $row) {
            $error = $this->validateRow($row);
            $values = ['name' => $row->name, 'channel' => $row->channel, 'handle' => $row->handle, 'phone' => $row->phone, 'email' => $row->email];

            if ($error !== null) {
                $summary['errors'][] = ['row' => $row->rowNumber, 'message' => $error, 'values' => $values];

                continue;
            }

            // For WhatsApp, the handle IS the phone number (E.164, no leading
            // '+') -- it's what actually gets used as the "to" recipient
            // when sending. Strip non-digits from whichever column actually
            // has a usable number: a "handle" cell that isn't a phone number
            // (e.g. free text, or literally the channel name) strips down to
            // nothing, so fall back to "phone" in that case too, rather than
            // only when "handle" is blank.
            if ($row->channel === 'whatsapp') {
                $source = preg_match('/[0-9]/', $row->handle ?? '') ? $row->handle : $row->phone;
                $handle = preg_replace('/\D/', '', $source ?? '');
                $local = ltrim($handle, '0');
                if (! empty($options['countryCode']) && ! str_starts_with((string) $source, '+')
                    && strlen($local) === (int) ($options['nationalLength'] ?? 10)) {
                    $handle = $options['countryCode'].$local;
                }
                if ($handle === '' || (! empty($options['countryCode']) && ! preg_match('/^[1-9]\d{7,14}$/D', $handle))) {
                    $summary['errors'][] = ['row' => $row->rowNumber, 'message' => 'Enter a valid WhatsApp number.', 'values' => $values];

                    continue;
                }
            } else {
                $handle = $row->handle;
            }

            $key = $row->channel.':'.$handle;
            if (isset($seen[$key])) {
                $summary['skipped']++;
                $duplicates++;
                continue;
            }
            $seen[$key] = true;

            $contact = Contact::query()->where('company_id', $companyId)
                ->where('channel', $row->channel)
                ->where('handle', $handle)
                ->first();

            if ($preview) {
                $alreadyLinked = $contact && $folder && $folder->contacts()->where('contact_id', $contact->id)->exists();
                if ($alreadyLinked) {
                    $duplicates++;
                    $summary['skipped']++;
                } elseif ($contact) {
                    $linked++;
                    $summary['attached']++;
                    $summary['skipped']++;
                } else {
                    $summary['created']++;
                    $summary['attached']++;
                }
                continue;
            }

            if ($contact) {
                $summary['skipped']++;
                if ($folder->contacts()->where('contact_id', $contact->id)->exists()) {
                    $duplicates++;
                } else {
                    $linked++;
                }
            } else {
                // Each company needs its own stage; the seeded global stage
                // can belong to a different company and is hidden by the scope.
                $defaultPipelineStageId ??= PipelineStage::query()->firstOrCreate(
                    ['id' => 'new-lead-'.($folder->company_id ?? 'global')],
                    [
                        'company_id' => $folder->company_id,
                        'name' => 'New Lead',
                        'position' => 0,
                        'color' => '#3B82C4',
                    ],
                )->id;

                $contact = Contact::query()->create([
                    'name' => $row->name,
                    'channel' => $row->channel,
                    'handle' => $handle,
                    'phone' => $row->channel === 'whatsapp' && ! empty($options['countryCode']) ? $handle : $row->phone,
                    'email' => $row->email,
                    'pipeline_stage_id' => $defaultPipelineStageId,
                    'deal_value' => 0,
                    'last_interaction_at' => now(),
                    'notes' => [],
                    'purchases' => [],
                ]);
                $summary['created']++;
            }

            if ($folder->contacts()->where('contact_id', $contact->id)->doesntExist()) {
                $folder->contacts()->attach($contact->id);
                $summary['attached']++;
            }
        }

        return [...$summary, 'headers' => $headers, 'linked' => $linked, 'duplicates' => $duplicates];
    }

    /**
     * @return array{list<string>, list<ContactImportRow>}
     */
    private function parseRows(UploadedFile $file, array $options): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        $sheetRows = $extension === 'xlsx'
            ? $this->parseXlsx($file)
            : $this->parseCsv($file);

        if (empty($sheetRows)) {
            return [[], []];
        }

        $heading = array_map(fn ($value) => trim((string) $value), array_shift($sheetRows));
        $header = array_map(fn ($value) => strtolower(ltrim($value, "\xEF\xBB\xBF")), $heading);

        $columnIndex = [];
        foreach (self::HEADER_MAP as $expected => $field) {
            $index = isset($options['mapping'][$field]) ? (int) $options['mapping'][$field] : array_search($expected, $header, true);
            if ($index !== false) {
                $columnIndex[$field] = $index;
            }
        }

        $rows = [];
        foreach ($sheetRows as $offset => $line) {
            if (array_filter($line, fn ($value) => trim((string) $value) !== '') === []) {
                continue;
            }

            $get = fn (string $field): ?string => isset($columnIndex[$field], $line[$columnIndex[$field]])
                ? trim((string) $line[$columnIndex[$field]]) ?: null
                : null;

            $rows[] = new ContactImportRow(
                rowNumber: $offset + 2,
                name: $get('name'),
                channel: $get('channel') ? strtolower($get('channel')) : (($options['mapping'] ?? []) ? 'whatsapp' : null),
                handle: $get('handle'),
                phone: $get('phone'),
                email: $get('email'),
            );
        }

        return [$heading, $rows];
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function parseCsv(UploadedFile $file): array
    {
        $rows = [];
        $handle = fopen($file->getRealPath(), 'r');

        while (($line = fgetcsv($handle)) !== false) {
            $rows[] = $line;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function parseXlsx(UploadedFile $file): array
    {
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);

        try {
            $spreadsheet = $reader->load($file->getRealPath());
        } catch (SpreadsheetException) {
            throw ValidationException::withMessages([
                'file' => 'The Excel file could not be read. Save it as a valid .xlsx workbook and try again.',
            ]);
        }

        try {
            return $spreadsheet->getActiveSheet()->toArray(null, true, false, false);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function validateRow(ContactImportRow $row): ?string
    {
        if (! $row->name) {
            return 'Name is required.';
        }

        if (mb_strlen($row->name) > 255 || mb_strlen($row->handle ?? '') > 255 || mb_strlen($row->phone ?? '') > 255
            || ($row->email && (mb_strlen($row->email) > 255 || ! filter_var($row->email, FILTER_VALIDATE_EMAIL)))) {
            return 'Correct the email address or shorten fields longer than 255 characters.';
        }

        if (! in_array($row->channel, ['whatsapp', 'instagram'], true)) {
            return 'Channel must be whatsapp or instagram.';
        }

        if ($row->channel === 'whatsapp') {
            if (! $row->handle && ! $row->phone) {
                return 'Handle or phone is required for WhatsApp contacts.';
            }
        } elseif (! $row->handle) {
            return 'Handle is required.';
        }

        return null;
    }
}
