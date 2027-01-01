<?php

namespace App\Api;

use App\Services\Integrations\IntegrationManager;
use App\Services\Integrations\NotificationDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 row 145 — birthdays and work anniversaries.
 *
 * - forViewer(): what the signed-in person sees on the web Overview and the mobile Today screen:
 *   their own wish (when today is their birthday / work anniversary), colleagues celebrating today
 *   and in the next days. Only day and month are shown (never the birth year).
 * - notifyDue(): the automated wish e-mail to the person celebrating, once per day (celebration_notices).
 *   Sent through the company's e-mail integration when one is set up, else through the platform mail.
 *   Runs daily (`celebrations:notify`) and, as a safety net when the scheduler isn't running, the first
 *   time someone of the company opens the celebrations in a day.
 *
 * People: the company's employees whose login isn't inactive / suspended / disabled. Feb 29 birthdays
 * and joining dates are celebrated on Feb 28 in other years. Anniversaries start at 1 year.
 */
class Celebrations
{
    public const BLOCKED = ['inactive', 'suspended', 'disabled', 'terminated', 'resigned'];

    public static function ready(): bool
    {
        return Schema::hasTable('celebration_notices');
    }

    /** The date a month-day falls on in $year (Feb 29 → Feb 28 in non-leap years). */
    public static function occurrence(string $date, int $year): Carbon
    {
        $d = Carbon::parse($date);
        $day = ($d->month === 2 && $d->day === 29 && ! Carbon::create($year)->isLeapYear()) ? 28 : $d->day;

        return Carbon::create($year, $d->month, $day)->startOfDay();
    }

    /** Next occurrence on or after $from. */
    private static function next(string $date, Carbon $from): Carbon
    {
        $n = self::occurrence($date, $from->year);

        return $n->lt($from) ? self::occurrence($date, $from->year + 1) : $n;
    }

    /** Active employees of a company with the fields needed. */
    private static function people(array $companyUserIds)
    {
        return DB::table('employees as t')->join('users as u', 'u.id', '=', 't.user_id')
            ->leftJoin('departments as d', 'd.id', '=', 't.department_id')
            ->whereIn('t.created_by', $companyUserIds)
            ->where(fn ($q) => $q->whereNull('u.status')->orWhereNotIn(DB::raw('lower(u.status)'), self::BLOCKED))
            ->where(fn ($q) => $q->whereNotNull('t.date_of_birth')->orWhereNotNull('t.date_of_joining'))
            ->get(['t.user_id', 'u.name', 'u.email', 'u.avatar', 't.date_of_birth', 't.date_of_joining', 'd.name as department']);
    }

    /**
     * Every celebration of the company from $from for $days days (0 = only $from).
     *
     * @return list<array{userId:int,name:string,email:?string,avatar:?string,department:?string,kind:string,years:?int,date:string,daysAway:int}>
     */
    public static function between(array $companyUserIds, Carbon $from, int $days): array
    {
        $from = $from->copy()->startOfDay();
        $out = [];
        foreach (self::people($companyUserIds) as $p) {
            if ($p->date_of_birth) {
                $n = self::next((string) $p->date_of_birth, $from);
                $away = (int) $from->diffInDays($n);
                if ($away <= $days) {
                    $out[] = ['userId' => (int) $p->user_id, 'name' => (string) $p->name, 'email' => $p->email, 'avatar' => $p->avatar, 'department' => $p->department,
                        'kind' => 'birthday', 'years' => null, 'date' => $n->toDateString(), 'daysAway' => $away];
                }
            }
            if ($p->date_of_joining) {
                $joined = Carbon::parse((string) $p->date_of_joining);
                $n = self::next((string) $p->date_of_joining, $from);
                $years = $n->year - $joined->year;
                $away = (int) $from->diffInDays($n);
                if ($years >= 1 && $away <= $days) {
                    $out[] = ['userId' => (int) $p->user_id, 'name' => (string) $p->name, 'email' => $p->email, 'avatar' => $p->avatar, 'department' => $p->department,
                        'kind' => 'anniversary', 'years' => $years, 'date' => $n->toDateString(), 'daysAway' => $away];
                }
            }
        }
        usort($out, fn ($a, $b) => [$a['daysAway'], $a['kind'], $a['name']] <=> [$b['daysAway'], $b['kind'], $b['name']]);

        return $out;
    }

    public static function ordinal(int $n): string
    {
        $s = ['th', 'st', 'nd', 'rd'];
        $v = $n % 100;

        return $n . ($s[($v - 20) % 10] ?? $s[$v] ?? $s[0]);
    }

    public static function wish(string $kind, string $name, ?int $years, string $company): array
    {
        $first = trim(explode(' ', trim($name))[0] ?? $name) ?: $name;
        if ($kind === 'birthday') {
            return ["Happy Birthday, {$first}!", "Wishing you a wonderful year ahead from everyone at {$company}."];
        }
        $y = (int) $years;

        return ["Happy " . self::ordinal($y) . " work anniversary, {$first}!",
            "Thank you for {$y} " . ($y === 1 ? 'year' : 'years') . " with {$company}. Here's to many more!"];
    }

    /** GET /celebrations — the signed-in person's view (web Overview, mobile Today). */
    public static function forViewer(ApiContext $ctx, int $days = 7): array
    {
        if ($ctx->isSuperAdmin()) {
            return ['me' => [], 'today' => [], 'upcoming' => []];
        }
        $companyId = (int) $ctx->companyId;
        self::notifyThrottled($companyId);
        $company = (string) DB::table('users')->where('id', $companyId)->value('name');
        $all = self::between($ctx->companyUserIds, now(), $days);
        $me = [];
        $today = [];
        $upcoming = [];
        foreach ($all as $c) {
            $row = ['id' => (string) $c['userId'], 'name' => $c['name'], 'avatar' => $c['avatar'], 'department' => $c['department'],
                'kind' => $c['kind'], 'years' => $c['years'], 'date' => $c['date'], 'daysAway' => $c['daysAway'],
                'label' => $c['daysAway'] === 0 ? 'Today' : ($c['daysAway'] === 1 ? 'Tomorrow' : Carbon::parse($c['date'])->format('D, M j'))];
            if ($c['daysAway'] === 0 && $c['userId'] === (int) $ctx->user->id) {
                [$title, $text] = self::wish($c['kind'], $c['name'], $c['years'], $company);
                $me[] = ['kind' => $c['kind'], 'years' => $c['years'], 'title' => $title, 'message' => $text];

                continue;
            }
            $c['daysAway'] === 0 ? $today[] = $row : $upcoming[] = $row;
        }

        return ['me' => $me, 'today' => $today, 'upcoming' => $upcoming, 'days' => $days];
    }

    /** At most once a day per company, from a request (safety net when the scheduler isn't running). */
    public static function notifyThrottled(int $companyId): void
    {
        if (! self::ready() || ! Cache::add("celebrations:notified:{$companyId}:" . now()->toDateString(), 1, 60 * 60 * 26)) {
            return;
        }
        try {
            self::notifyDue(now(), $companyId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Send today's wishes (once per person, kind and day).
     *
     * @return array{sent:int, skipped:int, failed:int}
     */
    public static function notifyDue(?Carbon $date = null, ?int $onlyCompany = null): array
    {
        $date = ($date ?? now())->copy()->startOfDay();
        $counts = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
        if (! self::ready()) {
            return $counts;
        }
        $companies = DB::table('users')->where('type', 'company')->when($onlyCompany, fn ($q) => $q->where('id', $onlyCompany))->get(['id', 'name']);
        foreach ($companies as $co) {
            $ids = DB::table('users')->where('created_by', $co->id)->pluck('id')->push((int) $co->id)->all();
            foreach (self::between($ids, $date, 0) as $c) {
                $claimed = DB::table('celebration_notices')->insertOrIgnore(['company_id' => $co->id, 'user_id' => $c['userId'], 'kind' => $c['kind'],
                    'on_date' => $date->toDateString(), 'years' => $c['years'], 'status' => 'sent', 'sent_at' => now()]);
                if (! $claimed) {
                    continue; // already wished today
                }
                [$status, $note] = self::send($c, (int) $co->id, (string) $co->name);
                DB::table('celebration_notices')->where('user_id', $c['userId'])->where('kind', $c['kind'])->where('on_date', $date->toDateString())
                    ->update(['status' => $status, 'note' => $note ? mb_substr($note, 0, 255) : null]);
                $counts[$status]++;
            }
        }

        return $counts;
    }

    /** @return array{0:string,1:?string} status + note */
    private static function send(array $c, int $companyId, string $company): array
    {
        if (empty($c['email'])) {
            return ['skipped', 'No e-mail address on file.'];
        }
        [$title, $text] = self::wish($c['kind'], $c['name'], $c['years'], $company);
        $first = trim(explode(' ', trim($c['name']))[0] ?? $c['name']);
        $body = "Dear {$first},\n\n{$title}\n{$text}\n\nWarm wishes,\n{$company}";
        $event = $c['kind'] === 'birthday' ? 'celebration.birthday' : 'celebration.anniversary';
        try {
            if (IntegrationManager::resolveForChannel($companyId, 'email')) {
                $r = app(NotificationDispatcher::class)->notify($event, $companyId, ['user_id' => $c['userId'], 'name' => $c['name'], 'email' => $c['email']],
                    ['subject' => $title, 'message' => $body, 'years' => (string) ($c['years'] ?? '')], ['email']);
                $s = $r[0]['status'] ?? 'failed';

                return [in_array($s, ['sent', 'delivered', 'queued'], true) ? 'sent' : 'failed', $r[0]['message'] ?? null];
            }
            Mail::raw($body, fn ($m) => $m->to($c['email'])->subject($title));

            return ['sent', null];
        } catch (\Throwable $e) {
            report($e);

            return ['failed', $e->getMessage()];
        }
    }
}
