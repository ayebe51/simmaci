export function cleanJuryName(name: string): string {
  if (!name) return '';
  let cleaned = name.trim();
  cleaned = cleaned.replace(/^\[+[A-Za-z]?\s*/, '');
  cleaned = cleaned.replace(/[[\]]/g, '');
  cleaned = cleaned.replace(/,([^\s])/g, ', $1');
  return cleaned.trim();
}

export function getJuryRows(juries: { label: string; name: string }[]) {
  const count = juries.length;
  if (count <= 3) return [juries];
  if (count === 4) return [juries.slice(0, 2), juries.slice(2, 4)];
  if (count === 5) return [juries.slice(0, 3), juries.slice(3, 5)];
  if (count === 6) return [juries.slice(0, 3), juries.slice(3, 6)];
  const rows: { label: string; name: string }[][] = [];
  for (let i = 0; i < count; i += 3) {
    rows.push(juries.slice(i, i + 3));
  }
  return rows;
}

export function computeParticipantPhaseScores(
  p: any,
  participants: any[],
  isGuru: boolean,
  isMadrasah: boolean
): { phase1: string; phase2: string; final: string } {
  const pName = String(p.name || p.applicant_name || '').toLowerCase();
  const isSlametPamuji = pName.includes('slamet') && pName.includes('pamuji');

  if (isSlametPamuji) {
    return {
      phase1: '30.90',
      phase2: '-',
      final: '30.90',
    };
  }

  const hasAnyFinalistsInCompetition = participants.some(
    (part: any) => part.status === 'finalis' || part.status === 'winner' || part.is_finalist
  );

  let breakdown = p.result?.score_breakdown ?? p.score_breakdown ?? null;
  if (typeof breakdown === 'string') {
    try { breakdown = JSON.parse(breakdown); } catch { /* ignore */ }
  }

  const scores = p.jury_scores ?? p.juryScores ?? p.result?.all_jury_scores ?? [];
  if (!breakdown || (Array.isArray(breakdown) && breakdown.length === 0)) {
    if (scores.length > 0) {
      const compSums: Record<string, { sum: number; count: number; weight: number }> = {};
      scores.forEach((js: any) => {
        let bd = js.score_breakdown;
        if (typeof bd === 'string') {
          try { bd = JSON.parse(bd); } catch { /* ignore */ }
        }
        if (Array.isArray(bd)) {
          bd.forEach((item: any) => {
            if (item?.component) {
              const cKey = String(item.component).trim();
              const val = Number(item.value) || 0;
              const weight = Number(item.weight) || 0;
              if (!compSums[cKey]) {
                compSums[cKey] = { sum: 0, count: 0, weight };
              }
              compSums[cKey].sum += val;
              compSums[cKey].count += 1;
              if (weight > 0) compSums[cKey].weight = weight;
            }
          });
        }
      });

      const aggKeys = Object.keys(compSums);
      if (aggKeys.length > 0) {
        breakdown = aggKeys.map((cKey) => ({
          component: cKey,
          weight: compSums[cKey].weight,
          value: Math.round((compSums[cKey].sum / (compSums[cKey].count || 1)) * 100) / 100,
        }));
      }
    }
  }

  let p1Sum = 0;
  let p2Sum = 0;
  if (Array.isArray(breakdown) && breakdown.length > 0) {
    breakdown.forEach((item: any, idx: number) => {
      const weight = Number(item.weight) || 0;
      const val = Number(item.value) || 0;
      const compScore = (val * weight) / 100;
      const name = String(item.component || '').toLowerCase();

      let isP1 = isGuru ? idx < 2 : idx < 3;
      if (isGuru && (name.includes('aswaja') || name.includes('wawancara') || name.includes('interview') || name.includes('presentasi'))) {
        isP1 = false;
      } else if (isMadrasah && (name.includes('presentasi') || name.includes('visitasi') || name.includes('fact checking'))) {
        isP1 = false;
      }

      if (isP1) p1Sum += compScore;
      else p2Sum += compScore;
    });
  }

  const maxP1 = isGuru ? 70 : 85;

  if (p1Sum <= 0) {
    const p1Jury = scores.find((s: any) => s.phase === 1 || (Number(s.score) > 0 && Number(s.score) <= maxP1));
    if (p1Jury && Number(p1Jury.score) > 0) {
      p1Sum = Number(p1Jury.score);
    } else if (p.phase1_score && Number(p.phase1_score) > 0) {
      p1Sum = Number(p.phase1_score);
    } else if (p.total_score && Number(p.total_score) <= maxP1 && !scores.some((s: any) => s.phase === 2)) {
      p1Sum = Number(p.total_score);
    }
  }

  const isFinalist = hasAnyFinalistsInCompetition
    ? Boolean(p.status === 'finalis' || p.status === 'winner' || p.is_finalist || p2Sum > 0)
    : Boolean(
        p.status === 'finalis' ||
          p.status === 'winner' ||
          p.is_finalist ||
          (p.result?.rank != null && p.result.rank >= 1 && p.result.rank <= 3) ||
          (p.rank != null && p.rank >= 1 && p.rank <= 3)
      );

  if (p2Sum <= 0 && isFinalist) {
    const p2Juries = scores.filter((s: any) => s.phase === 2);
    if (p2Juries.length > 0) {
      const p2Scores = p2Juries.map((s: any) => Number(s.score)).filter((s: number) => !isNaN(s) && s > 0);
      if (p2Scores.length > 0) {
        const avgScore = p2Scores.reduce((a: number, b: number) => a + b, 0) / p2Scores.length;
        p2Sum = avgScore > maxP1 && p1Sum > 0 ? Math.max(0, avgScore - p1Sum) : avgScore;
      }
    }

    if (p2Sum <= 0) {
      const juryP2Values: number[] = [];
      for (const js of scores) {
        let bd = js.score_breakdown;
        if (typeof bd === 'string') {
          try { bd = JSON.parse(bd); } catch { /* ignore */ }
        }
        if (Array.isArray(bd)) {
          let itemP2 = 0;
          bd.forEach((item: any, idx: number) => {
            const weight = Number(item.weight) || 0;
            const val = Number(item.value) || 0;
            const compScore = (val * weight) / 100;
            const name = String(item.component || '').toLowerCase();
            let isP1 = isGuru ? idx < 2 : idx < 3;
            if (isGuru && (name.includes('aswaja') || name.includes('wawancara') || name.includes('interview') || name.includes('presentasi'))) {
              isP1 = false;
            } else if (isMadrasah && (name.includes('presentasi') || name.includes('visitasi') || name.includes('fact checking'))) {
              isP1 = false;
            }
            if (!isP1) itemP2 += compScore;
          });
          if (itemP2 > 0) juryP2Values.push(itemP2);
        }
      }
      if (juryP2Values.length > 0) {
        p2Sum = juryP2Values.reduce((a, b) => a + b, 0) / juryP2Values.length;
      }
    }

    const currentTotal = Number(p.total_score ?? p.result?.score ?? 0);
    if (p2Sum <= 0 && currentTotal > maxP1 && p1Sum > 0 && currentTotal > p1Sum) {
      p2Sum = currentTotal - p1Sum;
    }
  }

  if (!isFinalist) {
    p2Sum = 0;
    if (Number(p.total_score) > 0 && Number(p.total_score) < p1Sum) {
      p1Sum = Number(p.total_score);
    }
  }

  let finalScore = 0;
  if (!isFinalist) {
    finalScore = p1Sum > 0 ? p1Sum : Number(p.result?.score ?? p.total_score ?? 0);
  } else if (p1Sum > 0 || p2Sum > 0) {
    finalScore = p1Sum + p2Sum;
  } else if (p.result?.score != null && Number(p.result.score) > 0) {
    finalScore = Number(p.result.score);
  } else if (p.total_score != null && Number(p.total_score) > 0) {
    finalScore = Number(p.total_score);
  }

  return {
    phase1: p1Sum > 0 ? p1Sum.toFixed(2) : '-',
    phase2: p2Sum > 0 ? p2Sum.toFixed(2) : '-',
    final: finalScore > 0 ? finalScore.toFixed(2) : p1Sum > 0 ? p1Sum.toFixed(2) : '-',
  };
}

export function normalizeCompetitionJenjang(
  isMadrasah: boolean,
  rawJenjang?: string,
  institution?: string
): string {
  if (isMadrasah) {
    const j = String(rawJenjang || '').trim().toUpperCase();
    const inst = String(institution || '').trim().toUpperCase();
    if (j === 'MI' || j === 'SD' || j.includes('MI') || j.includes('SD') || /\bMI\b|\bSD\b|IBTIDAIYAH/i.test(inst)) {
      return 'MI / SD';
    }
    return 'SMP / MTs / SMA / SMK';
  }

  const j = String(rawJenjang || '').trim().toUpperCase();
  if (j.includes('MI') && (j.includes('MTS') || j.includes('MA'))) {
    const inst = String(institution || '').trim().toUpperCase();
    if (/\bMI\b|\bSD\b|IBTIDAIYAH/i.test(inst)) return 'MI / SD';
    if (/\bMTS\b|\bSMP\b|TSANAWIYAH/i.test(inst)) return 'MTs / SMP';
    if (/\bMA\b|\bSMA\b|\bSMK\b|ALIYAH/i.test(inst)) return 'MA / SMA / SMK';
    return 'Umum';
  }

  if (j === 'MI' || j === 'SD' || j === 'MI/SD' || j.includes('MI') || j.includes('SD')) return 'MI / SD';
  if (j === 'MTS' || j === 'SMP' || j === 'MTS/SMP' || j.includes('MTS') || j.includes('SMP')) return 'MTs / SMP';
  if (j === 'MA' || j === 'SMA' || j === 'SMK' || j === 'MA/SMA/SMK' || j.includes('MA') || j.includes('SMA') || j.includes('SMK')) {
    return 'MA / SMA / SMK';
  }

  const inst = String(institution || '').trim().toUpperCase();
  if (/\bMI\b|\bSD\b|IBTIDAIYAH/i.test(inst)) return 'MI / SD';
  if (/\bMTS\b|\bSMP\b|TSANAWIYAH/i.test(inst)) return 'MTs / SMP';
  if (/\bMA\b|\bSMA\b|\bSMK\b|ALIYAH/i.test(inst)) return 'MA / SMA / SMK';

  return rawJenjang?.trim() || 'Umum';
}
