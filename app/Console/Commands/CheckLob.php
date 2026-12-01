<?php

namespace App\Console\Commands;

use App\Http\Controllers\LobWebhookController;
use App\Lob\LobClient;
use App\Lob\LobException;
use App\Models\PostcardDesign;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * End-to-end Lob check for ops: key, mode, an address check, and every active
 * design's Lob templates. --proof renders one TEST postcard from a design and
 * prints Lob's preview link (test keys only: nothing is printed or billed).
 */
class CheckLob extends Command
{
    protected $signature = 'piu:check-lob {--proof= : Render a test-mode postcard from this design id}';

    protected $description = 'Check the Lob key end to end (address check, designs; optional test proof)';

    public function handle(LobClient $lob): int
    {
        if (! $lob->configured()) {
            $this->error('LOB_API_KEY is not set in the environment.');

            return self::FAILURE;
        }
        $ok = true;
        $line = fn (string $step, bool $good, string $detail) => $this->line(sprintf('%-16s %s  %s', $step, $good ? 'OK  ' : 'FAIL', $detail));

        $line('API key', true, $lob->testMode() ? 'TEST mode: postcards are rendered, never printed, mailed or billed' : 'LIVE mode: postcards are printed, mailed and billed');

        try {
            // Test keys answer Lob's sample inputs; a live key checks a real address (counts toward the free 300/month).
            $check = $lob->testMode() ? $lob->verify('deliverable', '11111') : $lob->verify('1 COURT ST', '07960', 'MORRISTOWN');
            $line('Address check', true, "OK ({$check['deliverability']}".($check['city'] ? ", {$check['city']}" : '').')');
        } catch (LobException $e) {
            $line('Address check', false, $this->explain($e));
            $ok = false;
        }

        $url = rtrim((string) config('app.url'), '/').'/webhooks/lob';
        $last = Cache::get(LobWebhookController::LAST_EVENT_KEY);
        if ((string) config('piu.lob.webhook_secret') === '') {
            $line('Tracking', false, "LOB_WEBHOOK_SECRET not set. In Lob: Webhooks > create one for {$url} (postcard events), then copy its secret here.");
            $ok = false;
        } else {
            $line('Tracking', true, "webhook {$url}; last event ".($last ? CarbonImmutable::parse($last)->diffForHumans() : 'none yet'));
        }

        $designs = PostcardDesign::withoutGlobalScopes()->where('active', true)->get();
        if ($designs->isEmpty()) {
            $this->line(sprintf('%-16s %s  %s', 'Designs', '--  ', 'none yet: add one on the Postcard designs page'));
        }
        foreach ($designs as $d) {
            if ($d->isStarter()) {
                $line('Design', true, "{$d->name} ({$d->size->value}): built-in starter layout");

                continue;
            }
            foreach (['front' => (string) $d->front, 'back' => (string) $d->back] as $side => $art) {
                if (! str_starts_with($art, 'tmpl_')) {
                    continue; // a URL: Lob fetches it when the postcard is made
                }
                try {
                    $lob->template($art);
                    $line("Design {$side}", true, "{$d->name} ({$d->size->value}): template {$art} found");
                } catch (LobException $e) {
                    $line("Design {$side}", false, "{$d->name}: {$art}: ".$this->explain($e));
                    $ok = false;
                }
            }
        }

        if ($id = $this->option('proof')) {
            $ok = $this->proof($lob, (string) $id) && $ok;
        }

        $this->newLine();
        $ok ? $this->info('Lob is working.') : $this->error('Not working yet: fix the first FAIL above, then run this again.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function proof(LobClient $lob, string $id): bool
    {
        if (! $lob->testMode()) {
            $this->error('Proofs are only made with a TEST key (a live key would print and mail it).');

            return false;
        }
        $design = PostcardDesign::withoutGlobalScopes()->find($id);
        if ($design === null) {
            $this->error('No design with that id.');

            return false;
        }

        try {
            $card = $lob->createPostcard([
                'description' => 'PIU-mail proof: '.$design->name,
                'to' => ['name' => 'Current Resident', 'address_line1' => '1 COURT ST', 'address_city' => 'MORRISTOWN', 'address_state' => 'NJ', 'address_zip' => '07960'],
                'front' => $design->artwork('front'), 'back' => $design->artwork('back'), 'size' => $design->size->value,
                'mail_type' => config('piu.lob.mail_type'), 'use_type' => 'marketing',
            ] + array_filter(['merge_variables' => $design->mergeVariables('1 COURT ST')]), 'piu-proof-'.$design->id.'-'.now()->timestamp);
            $this->line(sprintf('%-16s %s  %s', 'Test proof', 'OK  ', $card['url'] ?? $card['id']));

            return true;
        } catch (LobException $e) {
            $this->line(sprintf('%-16s %s  %s', 'Test proof', 'FAIL', $this->explain($e)));

            return false;
        }
    }

    private function explain(LobException $e): string
    {
        $hint = match (true) {
            $e->status === 401 => 'the key is wrong (check LOB_API_KEY).',
            $e->status === 403 => 'this Lob account/plan is not allowed to do this.',
            $e->status === 404 => 'not found in this Lob account (test and live keys see different templates).',
            $e->status === 429 => 'Lob rate limit hit; try again in a minute.',
            $e->transient => 'Lob could not be reached; try again.',
            default => 'see Lob\'s message.',
        };

        return "HTTP {$e->status}: {$hint} Lob says: {$e->getMessage()}";
    }
}
