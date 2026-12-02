import { describe, expect, it } from 'vitest'
import { classifyTsi, computeThermal, currentImbalance, equivalentCurrentSquared, tsi } from './thermal'
import { activePowerKw, apparentPowerKva, computeEnergy, cuf, integrateEnergyKwh, loadingPercent, peakOffPeak, vuf } from './energy'

const ref = { va: 235, vb: 238, vc: 236, ia: 200, ib: 220, ic: 180 }

describe('thermal model (reference vector)', () => {
  const r = computeThermal(ref)
  it('features', () => {
    expect(r.ieq2).toBeCloseTo(40266.6667, 3)
    expect(r.iimb).toBeCloseTo(20, 9)
    expect(r.vdev).toBeCloseTo(-3.7647667, 6)
  })
  it('terms and theta', () => {
    expect(r.terms.current).toBeCloseTo(1.917096, 6)
    expect(r.terms.imbalance).toBeCloseTo(0.0166108, 6)
    expect(r.terms.voltage).toBeCloseTo(-0.0071532, 6)
    expect(r.theta).toBeCloseTo(0.954744, 5)
  })
  it('TSI and class', () => {
    expect(r.tsiRaw).toBeCloseTo(0.4918006, 6)
    expect(r.category).toBe('high')
  })
  it('boundaries', () => {
    expect(classifyTsi(0)).toBe('low')
    expect(classifyTsi(0.2)).toBe('moderate')
    expect(classifyTsi(0.4)).toBe('high')
    expect(classifyTsi(0.6)).toBe('veryhigh')
    expect(classifyTsi(0.8)).toBe('critical')
    expect(classifyTsi(1)).toBe('critical')
    expect(classifyTsi(-0.01)).toBe('below')
    expect(classifyTsi(1.01)).toBe('above')
  })
  it('raw TSI is preserved outside range', () => {
    const hi = computeThermal({ va: 240, vb: 240, vc: 240, ia: 300, ib: 300, ic: 300 })
    expect(hi.tsiRaw).toBeGreaterThan(1)
    expect(hi.tsiDisplay).toBe(1)
    expect(hi.outOfRange).toBe(true)
  })
  it('zero current is safe', () => {
    expect(currentImbalance(0, 0, 0)).toBeNull()
    const z = computeThermal({ va: 240, vb: 240, vc: 240, ia: 0, ib: 0, ic: 0 })
    expect(z.quality).toBe('no-load')
    expect(Number.isFinite(z.theta)).toBe(true)
  })
  it('normalisation endpoints', () => {
    expect(tsi(-0.86)).toBeCloseTo(0, 12)
    expect(tsi(2.83)).toBeCloseTo(1, 12)
    expect(equivalentCurrentSquared(3, 4, 0)).toBeCloseTo(25 / 3, 12)
  })
})

describe('energy analytics', () => {
  it('CUF/VUF max-deviation definitions', () => {
    expect(cuf(ref.ia, ref.ib, ref.ic)).toBeCloseTo(10, 9)
    expect(vuf(ref.va, ref.vb, ref.vc)).toBeCloseTo(0.7052186, 6)
    expect(cuf(100, 100, 100)).toBe(0)
    expect(cuf(0, 0, 0)).toBeNull()
  })
  it('apparent power and loading', () => {
    const s = apparentPowerKva(ref)
    expect(s).toBeCloseTo(141.84, 9)
    expect(loadingPercent(s)).toBeCloseTo(70.92, 9)
  })
  it('active power prefers meter value', () => {
    const r = { t: 0, ...ref, pfa: 0.9, pfb: 0.9, pfc: 0.9 }
    expect(activePowerKw(r)).toBeCloseTo(141.84 * 0.9, 9)
    expect(activePowerKw({ ...r, pKw: 99 })).toBe(99)
    expect(computeEnergy(r).maxPhase).toBe('b')
  })
  it('energy integration respects actual intervals', () => {
    const pts = [{ t: 0, p: 100 }, { t: 1_800_000, p: 100 }, { t: 3_600_000, p: 200 }]
    expect(integrateEnergyKwh(pts)).toBeCloseTo(50 + 75, 9)
    // a 3-hour gap is not integrated
    expect(integrateEnergyKwh([{ t: 0, p: 100 }, { t: 3 * 3_600_000, p: 100 }])).toBe(0)
  })
  it('peak / off-peak', () => {
    const r = peakOffPeak([{ p: 3 }, { p: 9 }, { p: 1 }])!
    expect(r.peakIndex).toBe(1)
    expect(r.offIndex).toBe(2)
  })
})
