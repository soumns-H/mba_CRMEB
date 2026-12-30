<?php
declare(strict_types=1);

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

final class MemberLevels
{
    public static function settings(): array
    {
        $row = Db::name('member_level_settings')->where('id', 1)->findOrFail();
        $rules = $row['tiers'] === null ? [] : json_decode($row['tiers'], true, 512, JSON_THROW_ON_ERROR);
        $tiers = [];
        foreach (config('member_levels.tiers') as $index => $tier) {
            $rule = $rules[$index] ?? [];
            $tier['upgradeThreshold'] = $rule['upgradeThreshold'] ?? $tier['upgradeThreshold'];
            $tier['multiplierHundredths'] = $rule['multiplierHundredths'] ?? 100;
            $tier['discountPercent'] = $rule['discountPercent'] ?? 100;
            $tier['benefits'] = $rule['benefits'] ?? [];
            $tiers[] = $tier;
        }
        return ['revision' => (int) $row['revision'], 'tiers' => $tiers, 'dailyBase' => self::dailyBase()];
    }

    public static function catalog(): array
    {
        return self::settings()['tiers'];
    }

    private static function dailyBase(): int
    {
        return max(1, min(1000000, (int) config('points.daily_reward', 10)));
    }

    public static function signInPoints(array $level): int
    {
        return intdiv(self::dailyBase() * $level['multiplierHundredths'], 100);
    }

    public static function save(int $actor, array $input): array
    {
        $rules = $input['tiers'] ?? null;
        $revision = $input['revision'] ?? null;
        $tiers = config('member_levels.tiers');
        if (!is_int($revision) || $revision < 0 || !is_array($rules) || !array_is_list($rules)
            || count($rules) !== count($tiers)) {
            throw self::invalid('请提交完整的五档会员等级及配置版本');
        }
        $previous = -1;
        $values = [];
        foreach ($tiers as $i => $tier) {
            $rule = $rules[$i];
            $code = $tier['code'];
            if (!is_array($rule) || ($rule['id'] ?? null) !== $tier['id']) {
                throw self::invalid('会员等级顺序不正确');
            }
            $threshold = $rule['upgradeThreshold'] ?? null;
            $multiplier = $rule['multiplierHundredths'] ?? null;
            $discount = $rule['discountPercent'] ?? null;
            $benefits = $rule['benefits'] ?? null;
            if (!is_int($threshold) || ($i === 0 && $threshold !== 0) || $threshold <= $previous || $threshold > 4294967295) {
                throw self::invalid("{$code} 门槛无效，首档须为 0，其余逐级递增");
            }
            if (!is_int($multiplier) || $multiplier < 100 || $multiplier > 1000) {
                throw self::invalid("{$code} 积分倍率须为 1 至 10 倍，最多两位小数");
            }
            if (!is_int($discount) || $discount < 1 || $discount > 100) {
                throw self::invalid("{$code} 折扣须为 0.1 至 10 折，最多一位小数");
            }
            if (!is_array($benefits) || !array_is_list($benefits) || count($benefits) > 10) {
                throw self::invalid("{$code} 最多配置 10 条权益");
            }
            $items = [];
            foreach ($benefits as $item) {
                if (!is_string($item) || trim($item) === '' || mb_strlen(trim($item)) > 80
                    || preg_match('/[\x00-\x1f\x7f]/u', $item) || in_array(trim($item), $items, true)) {
                    throw self::invalid("{$code} 权益需为不重复的单行文本，每条 1 至 80 字");
                }
                $items[] = trim($item);
            }
            $values[] = ['upgradeThreshold' => $threshold, 'multiplierHundredths' => $multiplier,
                'discountPercent' => $discount, 'benefits' => $items];
            $previous = $threshold;
        }

        return Db::transaction(function () use ($actor, $revision, $values) {
            $updated = Db::name('member_level_settings')->where('id', 1)->where('revision', $revision)->update([
                'revision' => $revision + 1, 'tiers' => json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'updated_by' => $actor, 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            if (!$updated) {
                throw new ApiException('MEMBER_LEVEL_CONFLICT', '配置已被其他管理员修改，请重新读取后再保存', 409);
            }
            $context = app(AuditContext::class);
            app(AuditWriter::class)->write([
                'event_type' => 'member_levels_updated', 'actor_user_id' => $actor, 'target_type' => 'member_levels',
                'target_id' => (string) ($revision + 1), 'result' => 'success', 'request_id' => $context->requestId,
                'ip' => $context->ip, 'user_agent' => substr($context->userAgent, 0, 255),
            ]);
            return self::settings();
        });
    }

    private static function invalid(string $message): ApiException
    {
        return new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, $message, 422);
    }

    public static function progress(int $earned, ?array $tiers = null): array
    {
        $tiers ??= self::catalog();
        $current = $tiers[0];
        $next = null;
        foreach ($tiers as $tier) {
            if ($earned < $tier['upgradeThreshold']) {
                $next = $tier;
                break;
            }
            $current = $tier;
        }
        return [
            'totalEarned' => $earned,
            'levelId' => $current['id'],
            'levelCode' => $current['code'],
            'levelName' => $current['name'],
            'levelThreshold' => $current['upgradeThreshold'],
            'multiplierHundredths' => $current['multiplierHundredths'],
            'discountPercent' => $current['discountPercent'],
            'benefits' => $current['benefits'],
            'nextLevel' => $next,
        ];
    }

    public static function forMember(int $id): array
    {
        return self::progress((int) (self::totals([$id])[$id]['earned'] ?? 0));
    }

    /** 按会员汇总，排除回退流水及被回退的原流水。 */
    public static function totals(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rows = Db::name('member_point_record')->alias('p')
            ->leftJoin('member_point_record r', 'r.reversal_of=p.id')
            ->whereIn('p.member_id', $ids)->whereNull('p.reversal_of')->whereNull('r.id')
            ->fieldRaw('p.member_id, SUM(GREATEST(p.delta,0)) AS earned, SUM(GREATEST(-p.delta,0)) AS spent')
            ->group('p.member_id')->select()->toArray();
        return array_column($rows, null, 'member_id');
    }
}
