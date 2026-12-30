<?php

namespace App\Services;

/**
 * Splits text into backend-friendly chunks. Chatterbox is short-form, so long
 * text must be broken into ~sentence-sized pieces, generated separately, and
 * concatenated.
 *
 * Text is first split into blocks (paragraphs / headings / list items), then
 * each block is packed into chunks on sentence boundaries up to a character
 * budget; an over-long sentence falls back to clause splitting, then a hard
 * word-wrap. {@see self::segment()} tags each chunk with the kind of pause that
 * should follow it so the audio layer can insert a longer silence at block
 * (paragraph) seams than at sentence seams.
 *
 * Blocks are detected from blank lines OR runs of spaces: the Bespoken Craft
 * plugin currently flattens a post to a single line and encodes every block
 * boundary as a run of (4) spaces rather than a newline, so the run-of-spaces
 * rule is what recovers paragraph structure from real traffic. Each block is
 * also cleaned of stray spacing the plugin emits (" ." -> ".", "word. ." ->
 * "word.") which otherwise reaches Chatterbox as awkward pauses / near-empty
 * fragments and amplifies its tendency to hallucinate noise.
 */
class TextChunker
{
    /** Pack sentences greedily up to the character budget (the default). */
    public const MODE_PACKED = 'packed';

    /** One sentence per chunk (over-long sentences still fall back to clause/word splits). */
    public const MODE_SENTENCE = 'sentence';

    /**
     * Back-compat helper returning just the chunk strings (no pause tags).
     *
     * @return array<int, string>
     */
    public function split(string $text, int $targetChars = 280): array
    {
        return array_map(static fn ($c) => $c['text'], $this->segment($text, $targetChars));
    }

    /**
     * Split text into chunks, each tagged with the pause that should follow it:
     * 'paragraph' after the last chunk of a block (when another block follows),
     * 'sentence' otherwise. The tag after the final chunk is unused.
     *
     * Chunks shorter than $minChars are merged into a neighbor so they are never
     * synthesized alone: Chatterbox is unreliable on very short inputs (a bare
     * "Why?" or a "The to-do list." heading) and tends to return silence or
     * garbage, dropping the words. Pass 0 to disable merging. See {@see
     * self::mergeShort()}.
     *
     * Separately, a short sentence (<= $shortTrailerWords words) that would END a
     * chunk is lifted to the START of the next chunk: Chatterbox tends to drop a
     * short TRAILING utterance (it ends generation early), but renders a short
     * LEADING phrase reliably. Pass 0 to disable. See {@see self::liftShortTrailers()}.
     *
     * $mode picks the packing strategy: MODE_PACKED (default) packs sentences
     * greedily up to $targetChars; MODE_SENTENCE gives every sentence its own
     * chunk. Both merge/lift guards still apply in sentence mode — a bare "Why?"
     * synthesized alone is exactly the input Chatterbox garbles, so very short
     * sentences still ride with a neighbor.
     *
     * @return array<int, array{text: string, breakAfter: 'sentence'|'paragraph'|'continuation'}>
     */
    public function segment(string $text, int $targetChars = 280, int $blockSpaceRun = 4, int $minChars = 0, int $shortTrailerWords = 0, string $mode = self::MODE_PACKED): array
    {
        $targetChars = max(1, $targetChars);

        $blocks = $this->blocks($text, $blockSpaceRun);
        if ($blocks === []) {
            return [];
        }

        $segments = [];
        $lastBlock = count($blocks) - 1;

        foreach ($blocks as $bi => $block) {
            $chunks = $mode === self::MODE_SENTENCE
                ? $this->sentenceChunks($block, $targetChars)
                : $this->packBlock($block, $targetChars);
            $lastChunk = count($chunks) - 1;

            foreach ($chunks as $ci => $chunk) {
                // A block's final chunk ends a paragraph; otherwise it's a
                // sentence seam within the block.
                $breakAfter = ($ci === $lastChunk && $bi !== $lastBlock) ? 'paragraph' : 'sentence';
                $segments[] = ['text' => $chunk, 'breakAfter' => $breakAfter];
            }
        }

        $segments = $this->mergeShort($segments, $targetChars, $minChars);
        $segments = $this->liftShortTrailers($segments, $shortTrailerWords);

        return $this->markContinuations($segments);
    }

    /**
     * Re-mark any seam that falls MID-SENTENCE as 'continuation' so the stitch
     * inserts only a small breath there — not the sentence/paragraph pause its
     * structural break would otherwise earn. Runs last, on the final text and
     * adjacency (after merge/lift), so a long sentence split across chunks reads
     * unbroken. See {@see isContinuation()}.
     *
     * @param  array<int, array{text: string, breakAfter: string}>  $segments
     * @return array<int, array{text: string, breakAfter: string}>
     */
    private function markContinuations(array $segments): array
    {
        $last = count($segments) - 1;

        for ($i = 0; $i < $last; $i++) {
            if (self::isContinuation($segments[$i]['text'], $segments[$i + 1]['text'])) {
                $segments[$i]['breakAfter'] = 'continuation';
            }
        }

        return $segments;
    }

    /**
     * Move a short trailing sentence (<= $maxWords words) off the END of a chunk
     * and onto the START of the next one, so it never ends a chunk on its own.
     * Chatterbox frequently drops a short final utterance (a one-word "Why?")
     * because it ends generation at the prior sentence boundary, but a short
     * phrase that LEADS a chunk — with speech after it — comes out reliably.
     *
     * Guards: only moves across a 'sentence' seam (a 'paragraph' seam is a block
     * boundary, and the short sentence genuinely ends that paragraph), and never
     * strips a chunk of its last real sentence — a chunk made only of short
     * sentences is left alone. Pass 0 to disable.
     *
     * @param  array<int, array{text: string, breakAfter: 'sentence'|'paragraph'|'continuation'}>  $segments
     * @return array<int, array{text: string, breakAfter: 'sentence'|'paragraph'|'continuation'}>
     */
    private function liftShortTrailers(array $segments, int $maxWords): array
    {
        if ($maxWords <= 0) {
            return $segments;
        }

        $lastIndex = count($segments) - 1;

        for ($i = 0; $i < $lastIndex; $i++) {
            if ($segments[$i]['breakAfter'] !== 'sentence') {
                continue;
            }

            $sentences = $this->sentences($segments[$i]['text']);

            // Peel trailing short sentences while a longer "anchor" sentence
            // remains, preserving their order at the front of the next chunk.
            $peeled = [];
            while (count($sentences) >= 2
                && $this->wordCount($sentences[count($sentences) - 1]) <= $maxWords
                && $this->hasLongSentence(array_slice($sentences, 0, -1), $maxWords)) {
                array_unshift($peeled, array_pop($sentences));
            }

            if ($peeled === []) {
                continue;
            }

            $segments[$i]['text'] = implode(' ', $sentences);
            $segments[$i + 1]['text'] = implode(' ', $peeled).' '.$segments[$i + 1]['text'];
        }

        return $segments;
    }

    /**
     * @param  array<int, string>  $sentences
     */
    private function hasLongSentence(array $sentences, int $maxWords): bool
    {
        foreach ($sentences as $sentence) {
            if ($this->wordCount($sentence) > $maxWords) {
                return true;
            }
        }

        return false;
    }

    private function wordCount(string $sentence): int
    {
        $words = preg_split('/\s+/u', trim($sentence), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? 0 : count($words);
    }

    /**
     * Merge chunks shorter than $minChars into a neighbor so nothing too short
     * is sent to the backend on its own. A short chunk is folded forward into
     * the following chunk when it fits (so a heading/short line leads into its
     * content and the pause before it is preserved), otherwise back into the
     * previous chunk, otherwise left alone (only when both neighbors are already
     * near the length cap). Iterates to a fixed point so runs of tiny chunks
     * settle.
     *
     * @param  array<int, array{text: string, breakAfter: 'sentence'|'paragraph'|'continuation'}>  $segments
     * @return array<int, array{text: string, breakAfter: 'sentence'|'paragraph'|'continuation'}>
     */
    private function mergeShort(array $segments, int $targetChars, int $minChars): array
    {
        if ($minChars <= 0) {
            return $segments;
        }

        $changed = true;
        while ($changed) {
            $changed = false;

            for ($i = 0, $count = count($segments); $i < $count; $i++) {
                if (count($segments) < 2 || mb_strlen($segments[$i]['text']) >= $minChars) {
                    continue;
                }

                $short = $segments[$i]['text'];

                // Prefer folding forward: the short line leads the next chunk and
                // the next chunk keeps its own trailing seam; the pause *before*
                // the short chunk (the previous chunk's seam) is preserved.
                if (isset($segments[$i + 1])
                    && mb_strlen($short) + 1 + mb_strlen($segments[$i + 1]['text']) <= $targetChars) {
                    $segments[$i + 1]['text'] = $short.' '.$segments[$i + 1]['text'];
                    array_splice($segments, $i, 1);
                    $changed = true;
                    break;
                }

                // Otherwise fold back into the previous chunk (e.g. a short tail);
                // the merged chunk inherits the short chunk's trailing seam.
                if (isset($segments[$i - 1])
                    && mb_strlen($segments[$i - 1]['text']) + 1 + mb_strlen($short) <= $targetChars) {
                    $segments[$i - 1]['text'] = $segments[$i - 1]['text'].' '.$short;
                    $segments[$i - 1]['breakAfter'] = $segments[$i]['breakAfter'];
                    array_splice($segments, $i, 1);
                    $changed = true;
                    break;
                }
            }
        }

        return $segments;
    }

    /**
     * Split text into cleaned, non-empty blocks. Boundaries are blank lines or
     * runs of >= $blockSpaceRun spaces (the plugin's block marker).
     *
     * @return array<int, string>
     */
    private function blocks(string $text, int $blockSpaceRun): array
    {
        $run = max(2, $blockSpaceRun);
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        $parts = preg_split('/\n[ \t]*\n+| {'.$run.',}/u', $text) ?: [$text];

        $blocks = [];
        foreach ($parts as $part) {
            $clean = $this->normalizeBlock($part);
            if ($clean !== '') {
                $blocks[] = $clean;
            }
        }

        return $blocks;
    }

    /**
     * Clean a single block's stray spacing before chunking.
     */
    private function normalizeBlock(string $block): string
    {
        // Collapse spaced double-terminators ("word. ." -> "word."), leaving
        // ellipses ("...", no internal whitespace) untouched. The lookahead
        // spares a mark that opens the next token ("Edit it. .env is next").
        $block = (string) preg_replace('/([.!?])(\s+[.!?](?![.!?]*[\p{L}\p{N}_\/]))+/u', '$1', $block);

        // Drop whitespace before punctuation ("editor ." -> "editor."), except
        // where the mark opens a token of its own: ".ssh", ".5", "../scripts",
        // ":root". Joining those ("the.ssh") makes the voice mispronounce them.
        // Possessive ++ stops "../" from backtracking to a lone ".".
        $block = (string) preg_replace('/\s+([,;]|[.:!?]++(?![\p{L}\p{N}_\/]))/u', '$1', $block);

        // Collapse remaining whitespace (incl. soft newlines) to single spaces.
        $block = trim((string) preg_replace('/\s+/u', ' ', $block));

        return $this->terminate($block);
    }

    /**
     * Port of the Bespoken plugin's block terminator: every block must end in
     * terminal punctuation, so a heading ("About 7× cheaper") reads as its own
     * sentence instead of running into the next block — mergeShort() folds a
     * short block forward with a bare space, and the TTS engines treat an
     * unpunctuated seam as mid-sentence. Trailing soft punctuation is swapped
     * for the period, matching what the plugin + TextNormalizer dedup rules
     * net out to ("Here's why:" -> "Here's why."); closing quotes/brackets are
     * looked through so a block ending in »stop."« is left alone.
     */
    private function terminate(string $block): string
    {
        if ($block === '' || preg_match('/[.!?…][\'"’”)\]»]*$/u', $block)) {
            return $block;
        }

        return rtrim((string) preg_replace('/[,;:]+$/u', '', $block)).'.';
    }

    /**
     * Does $text end a sentence — terminal punctuation (. ! ? …), looking through
     * any trailing closing quotes/brackets? Mirrors {@see terminate()}'s test.
     */
    public static function endsSentence(string $text): bool
    {
        return (bool) preg_match('/[.!?…][\'"’”)\]»]*$/u', rtrim($text));
    }

    /**
     * Is the seam between two adjacent chunks *mid-sentence*? True when $prevText
     * does not end a sentence and $nextText continues it (its first letter is
     * lowercase, looking past any opening quote/bracket). Such a seam is a long
     * sentence split by length, or a block boundary the reflowed text no longer
     * reflects (a bulleted list rewritten into running prose) — it wants only a
     * small breath, never a sentence/paragraph pause.
     *
     * Used two ways: when assigning a chunk's break (so new chunks store
     * 'continuation') and again at stitch time (so chunks whose text was reshaped
     * after chunking are still paced from their FINAL text — see ChunkGaps).
     */
    public static function isContinuation(string $prevText, string $nextText): bool
    {
        $prev = rtrim($prevText);
        $next = ltrim($nextText);

        if ($prev === '' || $next === '') {
            return false;
        }

        return ! self::endsSentence($prev)
            && (bool) preg_match('/^[\'"“”‘’(\[«]*\p{Ll}/u', $next);
    }

    /**
     * Greedily pack a cleaned block into chunks no longer than $targetChars,
     * splitting on sentence boundaries.
     *
     * @return array<int, string>
     */
    private function packBlock(string $block, int $targetChars): array
    {
        if (mb_strlen($block) <= $targetChars) {
            return [$block];
        }

        $chunks = [];
        $current = '';

        foreach ($this->sentences($block) as $sentence) {
            if (mb_strlen($sentence) > $targetChars) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                foreach ($this->splitLong($sentence, $targetChars) as $piece) {
                    $chunks[] = $piece;
                }

                continue;
            }

            $candidate = $current === '' ? $sentence : $current.' '.$sentence;
            if (mb_strlen($candidate) > $targetChars) {
                $chunks[] = $current;
                $current = $sentence;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return array_values(array_filter($chunks, static fn ($c) => trim($c) !== ''));
    }

    /**
     * MODE_SENTENCE packing: every sentence of a cleaned block becomes its own
     * chunk. $targetChars is not a packing budget here — it only bounds the
     * clause/word fallback for a single sentence that is itself over-long.
     *
     * @return array<int, string>
     */
    private function sentenceChunks(string $block, int $targetChars): array
    {
        $chunks = [];

        foreach ($this->sentences($block) as $sentence) {
            if (mb_strlen($sentence) > $targetChars) {
                foreach ($this->splitLong($sentence, $targetChars) as $piece) {
                    $chunks[] = $piece;
                }

                continue;
            }

            $chunks[] = $sentence;
        }

        return array_values(array_filter($chunks, static fn ($c) => trim($c) !== ''));
    }

    /**
     * @return array<int, string>
     */
    private function sentences(string $text): array
    {
        // Split after . ! ? (plus any trailing quotes/brackets) followed by space.
        $parts = preg_split('/(?<=[.!?])["\')\]]*\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return $parts ?: [$text];
    }

    /**
     * Break an over-long sentence on clause boundaries, then hard-wrap by words.
     *
     * @return array<int, string>
     */
    private function splitLong(string $sentence, int $targetChars): array
    {
        $clauses = preg_split('/(?<=[,;:])\s+/u', $sentence, -1, PREG_SPLIT_NO_EMPTY) ?: [$sentence];

        return $this->pack($clauses, $targetChars, fn ($clause) => $this->hardWrap($clause, $targetChars));
    }

    /**
     * Last resort: wrap by words up to the target length.
     *
     * @return array<int, string>
     */
    private function hardWrap(string $text, int $targetChars): array
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];

        return $this->pack($words, $targetChars, static fn ($word) => [$word]);
    }

    /**
     * Greedily pack pieces into chunks no longer than $targetChars. Pieces that
     * are themselves too long are handed to $overflow.
     *
     * @param  array<int, string>  $pieces
     * @param  callable(string): array<int, string>  $overflow
     * @return array<int, string>
     */
    private function pack(array $pieces, int $targetChars, callable $overflow): array
    {
        $chunks = [];
        $current = '';

        foreach ($pieces as $piece) {
            if (mb_strlen($piece) > $targetChars) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                foreach ($overflow($piece) as $sub) {
                    $chunks[] = $sub;
                }

                continue;
            }

            $candidate = $current === '' ? $piece : $current.' '.$piece;
            if (mb_strlen($candidate) > $targetChars && $current !== '') {
                $chunks[] = $current;
                $current = $piece;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }
}
