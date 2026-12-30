<?php

namespace Tests\Unit;

use App\Services\TextChunker;
use App\Services\TextNormalizer;
use PHPUnit\Framework\TestCase;

class TextChunkerTest extends TestCase
{
    public function test_pasted_bullet_list_becomes_one_sentence_per_item(): void
    {
        // End to end: a markdown bullet list, normalized then chunked, drops the
        // "*" markers and reads each item as its own sentence instead of one
        // run-on. Sentence mode surfaces the sentence boundaries as chunks.
        $text = (new TextNormalizer)->normalize(
            "After generation, a loop checks for:\n\n* missing or dropped words\n* truncated speech\n* stalls and repetitions\n* noise at the end of a clip"
        );

        $chunks = array_map(
            static fn ($s) => $s['text'],
            (new TextChunker)->segment($text, 280, mode: TextChunker::MODE_SENTENCE),
        );

        $this->assertSame([
            'After generation, a loop checks for.',
            'missing or dropped words.',
            'truncated speech.',
            'stalls and repetitions.',
            'noise at the end of a clip.',
        ], $chunks);
    }

    public function test_soft_wrapped_bullet_is_one_sentence_end_to_end(): void
    {
        // A hard-wrapped bullet stays a single sentence through the whole
        // pipeline — the wrap does not become a spurious sentence boundary.
        $text = (new TextNormalizer)->normalize(
            "* keeps the strongest result and stitches\n  the winners into the final audio\n* rerolls defective takes"
        );

        $chunks = array_map(
            static fn ($s) => $s['text'],
            (new TextChunker)->segment($text, 280, mode: TextChunker::MODE_SENTENCE),
        );

        $this->assertSame([
            'keeps the strongest result and stitches the winners into the final audio.',
            'rerolls defective takes.',
        ], $chunks);
    }

    public function test_short_text_is_a_single_chunk(): void
    {
        $this->assertSame(['Hello world.'], (new TextChunker)->split('Hello world.', 280));
    }

    public function test_long_text_splits_into_bounded_chunks(): void
    {
        $text = str_repeat('This is a sentence that is reasonably long and clear. ', 20);
        $chunks = (new TextChunker)->split($text, 120);

        $this->assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(120, mb_strlen($chunk));
        }
    }

    public function test_oversized_sentence_is_hard_wrapped(): void
    {
        $text = trim(str_repeat('word ', 120)); // ~599 chars, no sentence punctuation
        $chunks = (new TextChunker)->split($text, 80);

        $this->assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(80, mb_strlen($chunk));
        }
    }

    public function test_blank_text_returns_no_chunks(): void
    {
        $this->assertSame([], (new TextChunker)->split('   ', 280));
    }

    public function test_unpunctuated_block_gets_a_terminal_period(): void
    {
        // A pasted heading has no terminal punctuation; without the period it
        // runs straight into the next paragraph when merged (the plugin appends
        // one in Craft — Studio pastes never pass through the plugin).
        $segments = (new TextChunker)->segment("About 7× cheaper\n\nA 1,200-word article costs less here.", 280);

        $this->assertSame('About 7× cheaper.', $segments[0]['text']);
        $this->assertSame('A 1,200-word article costs less here.', $segments[1]['text']);
    }

    public function test_merged_heading_keeps_its_period(): void
    {
        // With min-chars merging on, the short heading folds forward — the
        // added period is what separates it from the paragraph's first sentence.
        $texts = array_map(
            static fn ($s) => $s['text'],
            (new TextChunker)->segment("About 7× cheaper\n\nA 1,200-word article costs less here.", 280, minChars: 40),
        );

        $this->assertSame(['About 7× cheaper. A 1,200-word article costs less here.'], $texts);
    }

    public function test_trailing_soft_punctuation_becomes_the_period(): void
    {
        // Same net result the plugin + normalizer dedup produce ("why:." -> "why.").
        $texts = array_map(
            static fn ($s) => $s['text'],
            (new TextChunker)->segment("Here's why:\n\nIt is cheaper.", 280),
        );

        $this->assertSame(["Here's why.", 'It is cheaper.'], $texts);
    }

    public function test_terminated_blocks_are_left_alone(): void
    {
        $texts = array_map(
            static fn ($s) => $s['text'],
            (new TextChunker)->segment("Really?\n\nHe said \"stop.\"\n\nWait…", 280),
        );

        $this->assertSame(['Really?', 'He said "stop."', 'Wait…'], $texts);
    }

    public function test_segment_splits_blocks_on_space_runs_and_tags_breaks(): void
    {
        // The Bespoken plugin flattens posts to one line, marking blocks with
        // 4-space runs. Sentences within a block keep a single space.
        $text = 'First block sentence one. Second sentence here.    Next block starts here.';
        $segments = (new TextChunker)->segment($text, 280);

        $this->assertCount(2, $segments);
        $this->assertSame('First block sentence one. Second sentence here.', $segments[0]['text']);
        $this->assertSame('paragraph', $segments[0]['breakAfter']);
        $this->assertSame('Next block starts here.', $segments[1]['text']);
    }

    public function test_segment_normalizes_stray_spacing_and_keeps_ellipsis(): void
    {
        // " ." and "word. ." are plugin artifacts; "..." is a real ellipsis.
        $text = 'You will not miss it. .    I use the editor .    Done...';
        $texts = array_map(
            static fn ($s) => $s['text'],
            (new TextChunker)->segment($text, 280)
        );

        $this->assertSame([
            'You will not miss it.',
            'I use the editor.',
            'Done...',
        ], $texts);
    }

    public function test_segment_tags_sentence_seams_within_a_block(): void
    {
        // A single block long enough to span multiple chunks: every seam is a
        // sentence seam (no paragraph break inside one block).
        $text = str_repeat('This is a sentence that is reasonably long and clear. ', 10);
        $segments = (new TextChunker)->segment($text, 120);

        $this->assertGreaterThan(1, count($segments));
        foreach ($segments as $segment) {
            $this->assertSame('sentence', $segment['breakAfter']);
            $this->assertLessThanOrEqual(120, mb_strlen($segment['text']));
        }
    }

    public function test_segment_tags_a_split_sentence_seam_as_continuation(): void
    {
        // A single over-long sentence (no internal terminal punctuation) is hard
        // split across chunks; each interior seam is mid-sentence, so it is tagged
        // 'continuation' — a small breath, not a sentence pause. Only the chunk
        // carrying the final period ends the sentence.
        $long = 'In this release we shipped a genuinely enormous number of interlocking '
            .'capabilities across the whole generation pipeline including chunking quality '
            .'scoring remediation stitching and delivery all of which had to be validated '
            .'end to end before we could confidently call the milestone complete.';
        $segments = (new TextChunker)->segment($long, 120, 4, 30, 3, TextChunker::MODE_SENTENCE);

        $this->assertGreaterThan(1, count($segments));
        $breaks = array_map(static fn ($s) => $s['breakAfter'], $segments);

        // Every interior seam is a continuation; nothing before the last chunk is
        // a sentence/paragraph pause.
        foreach (array_slice($breaks, 0, -1) as $break) {
            $this->assertSame('continuation', $break);
        }
    }

    public function test_ends_sentence_and_is_continuation_helpers(): void
    {
        $this->assertTrue(TextChunker::endsSentence('All done.'));
        $this->assertTrue(TextChunker::endsSentence('Really?"'));      // through a closing quote
        $this->assertTrue(TextChunker::endsSentence('Wait…'));
        $this->assertFalse(TextChunker::endsSentence('a list containing'));
        $this->assertFalse(TextChunker::endsSentence('the intro:'));

        // Mid-sentence: prev unterminated AND next continues lowercase.
        $this->assertTrue(TextChunker::isContinuation('application containing', 'the Studio editor;'));
        // A real boundary: prev ends a sentence.
        $this->assertFalse(TextChunker::isContinuation('The build is green.', 'ship it'));
        // Next opens a new sentence (capitalised) → not a continuation.
        $this->assertFalse(TextChunker::isContinuation('containing', 'The Studio editor'));
        // Empty either side → never a continuation (the final chunk has no next).
        $this->assertFalse(TextChunker::isContinuation('containing', ''));
    }

    public function test_segment_merges_short_chunk_forward_into_following_block(): void
    {
        // A short heading block ("The to-do list.", 15 chars) would be dropped by
        // Chatterbox if synthesized alone; it merges into the following block.
        $text = "You will not miss Redactor here today.\n\nThe to-do list.\n\nI have a routine set of tasks each time I use the editor.";
        $segments = (new TextChunker)->segment($text, 280, 4, 30);
        $texts = array_map(static fn ($s) => $s['text'], $segments);

        $this->assertSame([
            'You will not miss Redactor here today.',
            'The to-do list. I have a routine set of tasks each time I use the editor.',
        ], $texts);
        // The pause before the short line (previous block's seam) is preserved.
        $this->assertSame('paragraph', $segments[0]['breakAfter']);
    }

    public function test_segment_merges_short_final_chunk_backward(): void
    {
        // A short final chunk has no following block, so it folds back.
        $text = "This is a complete sentence that runs plenty long.\n\nOk.";
        $segments = (new TextChunker)->segment($text, 280, 4, 30);

        $this->assertSame(
            ['This is a complete sentence that runs plenty long. Ok.'],
            array_map(static fn ($s) => $s['text'], $segments)
        );
    }

    public function test_segment_does_not_merge_when_min_chars_is_zero(): void
    {
        // Default (0) keeps short standalone blocks as-is.
        $text = "You will not miss Redactor here today.\n\nThe to-do list.\n\nI have a routine set of tasks each time I use the editor.";
        $segments = (new TextChunker)->segment($text, 280, 4, 0);

        $this->assertCount(3, $segments);
        $this->assertSame('The to-do list.', $segments[1]['text']);
    }

    public function test_short_trailing_sentence_is_lifted_to_next_chunk(): void
    {
        // "Why?" would end the first chunk; lift it to lead the second instead.
        // Chunk budget forces a split before the final long sentence.
        $text = 'This first sentence is comfortably long on its own. Why? '
            .'This is the following long sentence that starts a new chunk.';
        $segments = (new TextChunker)->segment($text, 60, 4, 0, 3);
        $texts = array_map(static fn ($s) => $s['text'], $segments);

        $this->assertCount(2, $segments);
        $this->assertSame('This first sentence is comfortably long on its own.', $texts[0]);
        $this->assertStringStartsWith('Why?', $texts[1]);
    }

    public function test_short_trailer_is_not_lifted_across_a_paragraph_break(): void
    {
        // A short sentence that ends a paragraph genuinely belongs to it; moving
        // it would change meaning and cross a block seam, so it stays put.
        $text = "This sentence comfortably ends the first paragraph. Why?\n\nThis sentence opens the second paragraph here.";
        $segments = (new TextChunker)->segment($text, 280, 4, 0, 3);

        $this->assertCount(2, $segments);
        $this->assertSame('paragraph', $segments[0]['breakAfter']);
        $this->assertStringEndsWith('Why?', $segments[0]['text']);
    }

    public function test_short_trailer_is_kept_when_it_is_the_final_chunk(): void
    {
        // Nothing follows the last chunk, so a trailing short sentence has nowhere
        // to go and is left in place.
        $text = 'This long opening sentence carries the chunk on its own. Why?';
        $segments = (new TextChunker)->segment($text, 280, 4, 0, 3);

        $this->assertCount(1, $segments);
        $this->assertStringEndsWith('Why?', $segments[0]['text']);
    }

    public function test_lifting_is_disabled_by_default(): void
    {
        // Without the 5th arg the trailing short sentence stays where greedy
        // packing put it (back-compat with existing callers/tests).
        $text = 'This first sentence is comfortably long on its own. Why? '
            .'This is the following long sentence that starts a new chunk.';
        $segments = (new TextChunker)->segment($text, 60);

        $this->assertStringEndsWith('Why?', $segments[0]['text']);
    }

    public function test_sentence_mode_gives_each_sentence_its_own_chunk(): void
    {
        // Packed mode would fit all three sentences in one 280-char chunk;
        // sentence mode keeps them separate.
        $text = 'This is the first full sentence of the block. '
            .'This is the second full sentence of the block. '
            .'This is the third full sentence of the block.';
        $segments = (new TextChunker)->segment($text, 280, 4, 0, 0, TextChunker::MODE_SENTENCE);

        $this->assertSame([
            'This is the first full sentence of the block.',
            'This is the second full sentence of the block.',
            'This is the third full sentence of the block.',
        ], array_map(static fn ($s) => $s['text'], $segments));
        $this->assertSame('sentence', $segments[0]['breakAfter']);
    }

    public function test_sentence_mode_tags_paragraph_seams_between_blocks(): void
    {
        $text = "First sentence of the opening block. Second sentence of the opening block.\n\nThe next block opens right here.";
        $segments = (new TextChunker)->segment($text, 280, 4, 0, 0, TextChunker::MODE_SENTENCE);

        $this->assertCount(3, $segments);
        $this->assertSame('sentence', $segments[0]['breakAfter']);
        $this->assertSame('paragraph', $segments[1]['breakAfter']);
    }

    public function test_sentence_mode_still_splits_an_oversized_sentence(): void
    {
        $text = trim(str_repeat('word ', 40)); // ~199 chars, no sentence punctuation
        $segments = (new TextChunker)->segment($text, 80, 4, 0, 0, TextChunker::MODE_SENTENCE);

        $this->assertGreaterThan(1, count($segments));
        foreach ($segments as $segment) {
            $this->assertLessThanOrEqual(80, mb_strlen($segment['text']));
        }
    }

    public function test_sentence_mode_still_merges_very_short_sentences(): void
    {
        // A bare "Why?" is exactly the input Chatterbox garbles, so the
        // min-chars merge guard applies in sentence mode too.
        $text = 'This opening sentence is comfortably long on its own. Why? '
            .'This closing sentence is also comfortably long here.';
        $segments = (new TextChunker)->segment($text, 280, 4, 30, 0, TextChunker::MODE_SENTENCE);

        $this->assertSame([
            'This opening sentence is comfortably long on its own.',
            'Why? This closing sentence is also comfortably long here.',
        ], array_map(static fn ($s) => $s['text'], $segments));
    }

    public function test_keeps_the_space_before_a_token_that_starts_with_punctuation(): void
    {
        foreach ([
            'I had been storing keys in the .ssh directory on my Mac.',
            'Add it to your .gitignore file. .env files hold secrets.',
            'It runs on .NET and costs .5 cents.',
            'Run ./deploy from ../scripts first.',
            'Set it on the :root selector with !important after it.',
        ] as $text) {
            $this->assertSame([$text], array_column((new TextChunker)->segment($text), 'text'), $text);
        }
    }

    public function test_still_joins_stray_punctuation_to_the_preceding_word(): void
    {
        foreach ([
            'Open the editor .' => 'Open the editor.',
            'Open the editor , then type .' => 'Open the editor, then type.',
            'Red ,green ;blue.' => 'Red,green;blue.',
            'He waited ... then left !' => 'He waited... then left!',
            'She said "open the editor ."' => 'She said "open the editor."',
            'All done. . .' => 'All done.',
        ] as $text => $expected) {
            $this->assertSame([$expected], array_column((new TextChunker)->segment($text), 'text'), $text);
        }
    }
}
