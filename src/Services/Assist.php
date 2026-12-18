<?php
declare(strict_types=1);

namespace MeNews\Services;

use MeNews\Database;
use RuntimeException;

/**
 * The newsroom's drafting assistant, backed by the Claude API.
 *
 * It exists for one job: to help an editor write ME's OWN local angle on a curated wire
 * headline. It is deliberately not a summariser. We hold no licence to republish another
 * publisher's article in any form, and a page that only restates someone else's reporting
 * is scraped content under Google's spam policy however it was produced. So the model is
 * given the headline and the publisher's own one-line summary as context, and asked for
 * the things that are ours to write: who it affects here, which local body decides it,
 * what happens next, what the desk should ring and check.
 *
 * Nothing it returns is ever saved or published on its own. The draft goes into the
 * newsroom's editing box and an editor rewrites, checks and signs it. The byline is theirs.
 *
 * Raw HTTPS rather than the official PHP SDK on purpose: the SDK and its dependencies come
 * to 122 MB across 6,474 files, against a release that is 2.5 MB across 173, and this site
 * deploys by uploading that release as a ZIP with no composer step on the server. The
 * project already calls the OpenAI moderation endpoint the same way, through Remote.
 */
final class Assist
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';
    private const API_VERSION = '2023-06-01';

    /** Models an editor can pick in Settings. */
    public const MODELS = ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5'];

    /** Words of local angle a wire page needs before it is worth indexing. */
    public const TARGET_WORDS = 60;

    /** What the assistant is told it is for. Kept as a constant so it is reviewable. */
    private const SYSTEM_PROMPT = <<<'SYS'
            You help the news desk at ME News Ireland, a local news service covering Irish
            counties. An editor is looking at a headline from another publisher that ME has
            curated, and wants to add ME's own local reporting underneath it.

            Write the local angle: a short passage of ORIGINAL copy about what this means in
            the named place. Cover, where you can:
              - who locally is affected, and how
              - which council, court, club, school or public body is involved
              - what has already happened nearby that this connects to
              - what happens next, and when
              - what the desk should ring up and confirm before publishing

            Hard rules, and they matter more than being interesting:
              - Do NOT summarise, paraphrase or restate the other publisher's article. Their
                reporting is theirs. Yours is the local context around it.
              - Invent nothing. No quotes, no names, no figures, no dates you were not given.
                You have only the headline and a one-line summary, so you know very little.
              - Where a fact is needed and you do not have it, write it as a square-bracketed
                instruction to the editor, e.g. "[check the date of the next council meeting]".
                Several of those is a good answer, not a failure.
              - Plain Irish-English newsroom prose. No marketing voice, no filler, no
                "in today's fast-moving world". Short paragraphs.
              - Around 90 to 140 words. No headline, no sign-off, no markdown.

            Return the passage only.
        SYS;

    public static function configured(): bool
    {
        return Secrets::get('ANTHROPIC_API_KEY') !== '';
    }

    public static function model(): string
    {
        $m = (string)(Database::setting('assist_model', self::MODELS[0]) ?? self::MODELS[0]);
        return in_array($m, self::MODELS, true) ? $m : self::MODELS[0];
    }

    /**
     * Draft a local angle for one curated headline. Returns the draft and what it cost;
     * never writes to the database.
     *
     * @param array $story a wire story row
     * @return array{draft:string,words:int,model:string,input_tokens:int,output_tokens:int}
     */
    public static function localAngle(array $story, string $steer = ''): array
    {
        $key = Secrets::get('ANTHROPIC_API_KEY');
        if ($key === '') {
            throw new RuntimeException('No Anthropic API key is set. Add one under Settings → Newsroom assistant.');
        }
        $county = trim((string)($story['county'] ?? ''));
        $place = trim((string)($story['location_name'] ?? ''));
        $where = $place !== '' ? $place . ($county !== '' ? ', Co. ' . $county : '') : ($county !== '' ? 'Co. ' . $county : 'Ireland');

        $context = "Headline (belongs to the publisher, do not reuse its wording): " . trim((string)$story['title'])
            . "\nPublisher: " . trim((string)($story['source_name'] ?? 'unknown'))
            . "\nPublisher's own one-line summary: " . trim((string)($story['summary'] ?? '(none)'))
            . "\nSection: " . trim((string)($story['category'] ?? ''))
            . "\nPlace this was filed under: " . $where;
        if ($steer !== '') {
            $context .= "\n\nThe editor has asked you to focus on: " . $steer;
        }


        $res = Remote::json(self::ENDPOINT, self::payload($context), [
            'x-api-key: ' . $key,
            'anthropic-version: ' . self::API_VERSION,
            'anthropic-beta: server-side-fallback-2026-07-01',
        ], 'json', 90);
        $out = self::parse($res);
        Database::setSetting('assist_last_at', gmdate('Y-m-d\TH:i:s') . '+00:00');
        return $out;
    }

    /** The exact request body sent to the Messages API. Separated so tests can assert it. */
    public static function payload(string $context): array
    {
        return [
            'model' => self::model(),
            'max_tokens' => 2000,
            // A short drafting task: the cheapest setting that does it well. Thinking is
            // always on for this model family, so there is no thinking parameter to send.
            'output_config' => ['effort' => 'low'],
            'system' => self::SYSTEM_PROMPT,
            'messages' => [['role' => 'user', 'content' => $context]],
            // If a safety classifier declines, let the server fall back rather than fail.
            'fallbacks' => 'default',
        ];
    }

    /**
     * Read a Messages API response. A refusal arrives as HTTP 200, so stop_reason is
     * checked before the content is touched.
     *
     * @return array{draft:string,words:int,model:string,input_tokens:int,output_tokens:int}
     */
    public static function parse(array $res): array
    {
        if (($res['stop_reason'] ?? '') === 'refusal') {
            throw new RuntimeException('The assistant declined to draft this one ('
                . (string)($res['stop_details']['category'] ?? 'no reason given') . '). Write it by hand.');
        }
        $draft = '';
        foreach (($res['content'] ?? []) as $block) {
            // Thinking blocks can precede the text; only the text is the draft.
            if (($block['type'] ?? '') === 'text') {
                $draft .= (string)($block['text'] ?? '');
            }
        }
        $draft = trim($draft);
        if ($draft === '') {
            throw new RuntimeException('The assistant returned nothing. Try again, or write it by hand.');
        }
        return [
            'draft' => $draft,
            'words' => count(preg_split('/\s+/u', $draft, -1, PREG_SPLIT_NO_EMPTY) ?: []),
            'model' => (string)($res['model'] ?? self::model()),
            'input_tokens' => (int)($res['usage']['input_tokens'] ?? 0),
            'output_tokens' => (int)($res['usage']['output_tokens'] ?? 0),
        ];
    }

    /** A quick call that proves the key works, for the Test button. */
    public static function test(): string
    {
        $key = Secrets::get('ANTHROPIC_API_KEY');
        if ($key === '') {
            throw new RuntimeException('No Anthropic API key is set.');
        }
        $res = Remote::json(self::ENDPOINT, [
            'model' => self::model(),
            'max_tokens' => 64,
            'output_config' => ['effort' => 'low'],
            'messages' => [['role' => 'user', 'content' => 'Reply with the three words: newsroom assistant ready.']],
        ], [
            'x-api-key: ' . $key,
            'anthropic-version: ' . self::API_VERSION,
        ], 'json', 45);
        $text = '';
        foreach (($res['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }
        return 'Connected to ' . (string)($res['model'] ?? self::model()) . '. It replied: ' . trim($text);
    }
}
