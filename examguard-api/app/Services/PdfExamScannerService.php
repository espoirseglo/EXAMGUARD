<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class PdfExamScannerService
{
    private const MAX_SLOTS = 100;

    /**
     * Scan a PDF exam subject and generate the answer slots.
     *
     * @return array{page_count:int, detected_questions_count:int, answer_slots:array<int, array{index:int, label:string, suggested_lines:int, prompt_hint:string}>}
     */
    public function scan(string $absolutePath): array
    {
        $binary = @file_get_contents($absolutePath);
        if ($binary === false) {
            $binary = '';
        }

        $pageCount = $this->countPages($absolutePath, $binary);
        $text = $this->extractText($absolutePath, $binary);
        $questionNumbers = $this->detectQuestionNumbers($text);

        $slots = $questionNumbers !== []
            ? $this->buildSlotsFromQuestions($questionNumbers, $text)
            : $this->buildFallbackSlots($pageCount);

        return [
            'page_count' => $pageCount,
            'detected_questions_count' => count($slots),
            'answer_slots' => $slots,
        ];
    }

    private function countPages(string $path, string $binary): int
    {
        if (preg_match_all('/\/Type\s*\/Page\b/', $binary, $matches) && count($matches[0]) > 0) {
            return count($matches[0]);
        }

        $info = $this->runTool(['pdfinfo', $path], 5);
        if ($info !== null && preg_match('/Pages:\s*(\d+)/', $info, $match)) {
            return max(1, (int) $match[1]);
        }

        return 1;
    }

    private function extractText(string $path, string $binary): string
    {
        $output = $this->runTool(['pdftotext', '-layout', $path, '-'], 10);
        if ($output !== null && trim($output) !== '') {
            return $output;
        }

        return $this->extractTextFromRawPdf($binary);
    }

    private function extractTextFromRawPdf(string $binary): string
    {
        if ($binary === '') {
            return '';
        }

        $chunks = [];

        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $binary, $matches)) {
            foreach ($matches[1] as $stream) {
                $decoded = $stream;
                $inflated = @gzuncompress($stream);
                if ($inflated === false) {
                    $inflated = @gzinflate($stream);
                }
                if ($inflated !== false) {
                    $decoded = $inflated;
                }

                if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $decoded, $strings)) {
                    foreach ($strings[1] as $value) {
                        $chunks[] = stripcslashes($value);
                    }
                }
            }
        }

        return implode(' ', $chunks);
    }

    /**
     * @return array<int, int>
     */
    private function detectQuestionNumbers(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $numbers = [];
        $patterns = [
            '/(?<![A-Za-z])(?:question|exercice|probleme|problème|partie|section)\s*(?:n[°o]\s*)?(\d{1,3})(?![0-9])/iu',
            '/(?<![A-Za-z])Q\s*\.?\s*(\d{1,3})(?![0-9])/u',
            '/^\s*(\d{1,3})\s*[\.\)\-:]\s+/mu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches)) {
                foreach ($matches[1] as $value) {
                    $number = (int) $value;
                    if ($number >= 1 && $number <= self::MAX_SLOTS) {
                        $numbers[$number] = true;
                    }
                }
            }
        }

        $numbers = array_keys($numbers);
        sort($numbers);

        return array_slice($numbers, 0, self::MAX_SLOTS);
    }

    /**
     * @param  array<int, int>  $numbers
     * @return array<int, array{index:int, label:string, suggested_lines:int, prompt_hint:string}>
     */
    private function buildSlotsFromQuestions(array $numbers, string $text): array
    {
        $count = max(1, count($numbers));
        $averageChars = (int) floor(strlen($text) / $count);
        $lines = max(3, min(14, (int) ceil($averageChars / 90)));

        $slots = [];
        foreach (array_values($numbers) as $position => $number) {
            $slots[] = [
                'index' => $position + 1,
                'label' => 'Question '.$number,
                'suggested_lines' => $lines,
                'prompt_hint' => 'Rédigez votre réponse à la question '.$number.'...',
            ];
        }

        return $slots;
    }

    /**
     * @return array<int, array{index:int, label:string, suggested_lines:int, prompt_hint:string}>
     */
    private function buildFallbackSlots(int $pageCount): array
    {
        $pages = max(1, $pageCount);
        $slotCount = max(1, min(40, $pages));
        $lines = 4 + min(6, (int) floor($pages / 3));

        $slots = [];
        for ($i = 1; $i <= $slotCount; $i++) {
            $slots[] = [
                'index' => $i,
                'label' => 'Réponse '.$i,
                'suggested_lines' => $lines,
                'prompt_hint' => 'Saisissez votre réponse pour le bloc '.$i.' (page '.$i.' sur '.$slotCount.')...',
            ];
        }

        return $slots;
    }

    /**
     * @param  array<int, string>  $command
     */
    private function runTool(array $command, int $timeout): ?string
    {
        try {
            $process = new Process($command);
            $process->setTimeout($timeout);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            return $process->getOutput();
        } catch (\Throwable) {
            return null;
        }
    }
}
