import { motion } from 'framer-motion'
import { useMemo } from 'react'
import { TSI_CATEGORIES } from '@/lib/models/thermal'
import { cx } from './ui'

/** Five-band TSI scale with an animated marker. Raw value outside 0–1 pins to the edge with an arrow. */
export function TsiScale({ value, compact = false }: { value: number; compact?: boolean }) {
  const pos = Math.min(1, Math.max(0, value))
  const out = value < 0 || value > 1
  return (
    <div>
      <div className="relative">
        <div className="flex h-2.5 gap-[3px] overflow-hidden rounded-full">
          {TSI_CATEGORIES.map((c) => <div key={c.id} className="flex-1" style={{ background: c.color, opacity: 0.88 }} />)}
        </div>
        <motion.div className="absolute -top-[5px]" initial={false} animate={{ left: `${pos * 100}%` }} transition={{ type: 'spring', stiffness: 120, damping: 20 }} style={{ x: '-50%' }}>
          <div className="h-5 w-[3px] rounded-full bg-ink shadow-[0_0_0_3px_rgb(var(--s1))]" />
        </motion.div>
      </div>
      {!compact && (
        <div className="mt-2 grid grid-cols-5 text-[10.5px] text-ink3">
          {TSI_CATEGORIES.map((c) => <span key={c.id} className="truncate">{c.label}</span>)}
        </div>
      )}
      {out && <div className="mt-1.5 text-[11px] text-[#E2C044]">Raw value {value.toFixed(3)} is outside the model's 0–1 reference range</div>}
    </div>
  )
}

export function Sparkline({ data, color = 'rgb(var(--ink2))', height = 36, className, fill = true, domain }: { data: number[]; color?: string; height?: number; className?: string; fill?: boolean; domain?: [number, number] }) {
  const { d, area } = useMemo(() => {
    if (data.length < 2) return { d: '', area: '' }
    const lo = domain ? domain[0] : Math.min(...data)
    const hi = domain ? domain[1] : Math.max(...data)
    const span = hi - lo || 1
    const pts = data.map((v, i) => [(i / (data.length - 1)) * 100, 100 - ((v - lo) / span) * 92 - 4])
    const d = pts.map((p, i) => `${i ? 'L' : 'M'}${p[0].toFixed(2)},${p[1].toFixed(2)}`).join('')
    return { d, area: `${d}L100,100L0,100Z` }
  }, [data, domain])
  return (
    <svg viewBox="0 0 100 100" preserveAspectRatio="none" className={cx('w-full overflow-visible', className)} style={{ height }} aria-hidden>
      {fill && <path d={area} fill={color} opacity={0.1} />}
      <path d={d} fill="none" stroke={color} strokeWidth={1.6} vectorEffect="non-scaling-stroke" strokeLinejoin="round" />
    </svg>
  )
}
