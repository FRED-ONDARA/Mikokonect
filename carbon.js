// ESTIMATED carbon potential. NOT verified. NOT a tradable credit.
// !! PLACEHOLDER VALUES !! Replace with species-specific allometric equations from
// published literature (and cite them) before showing real numbers to partners.
// Units: kg CO2e per surviving tree by age band (above-ground only; soil carbon not included).
const BANDS = [
  { maxYears: 1,  low: 0.2, mid: 0.5, high: 1.0 },
  { maxYears: 3,  low: 1,   mid: 3,   high: 6 },
  { maxYears: 10, low: 8,   mid: 20,  high: 40 },
  { maxYears: 99, low: 30,  mid: 70,  high: 130 }
];
function estimate(survivingTrees, ageYears) {
  const b = BANDS.find(x => ageYears <= x.maxYears);
  return { low: Math.round(survivingTrees * b.low), medium: Math.round(survivingTrees * b.mid), high: Math.round(survivingTrees * b.high),
    unit: 'kg CO2e (range)', note: 'Estimate only. Not verified. Not a tradable credit.' };
}
module.exports = { estimate };
