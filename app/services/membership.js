export function tierBenefits(tier = {}) {
  const multiplier = (tier.multiplierHundredths ?? 100) / 100;
  const percent = tier.discountPercent ?? 100;
  return {
    rateText: multiplier + ' 倍',
    discountText: percent === 100 ? '无折扣' : (percent / 10) + ' 折',
    benefits: tier.benefits || []
  };
}

// 等级与门槛由服务端确定，进度仅计算当前档到下一档的区间。
export function membership(account = {}) {
  const { levelCode = '', levelName = '', nextLevel, levelThreshold = 0, totalEarned = 0 } = account;
  const balance = Number(account.balance ?? account.pointsBalance ?? 0);
  const remaining = nextLevel ? Math.max(0, nextLevel.upgradeThreshold - balance) : 0;
  const span = nextLevel ? nextLevel.upgradeThreshold - levelThreshold : 0;
  return {
    ...tierBenefits(account),
    levelCode, levelName, totalEarned, balance, levelId: account.levelId || levelCode.slice(2),
    levelLabel: [levelCode, levelName].filter(Boolean).join(' '),
    progress: !levelCode ? 0 : span > 0 ? Math.max(0, Math.min(100, Math.floor(100 * (balance - levelThreshold) / span))) : 100,
    progressHint: !levelCode ? '' : nextLevel ? '再获 ' + remaining + ' 分升至' + nextLevel.name : '已达最高等级'
  };
}
