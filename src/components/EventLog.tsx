import {useEffect,useState} from 'react'
import {BRIDGE_HTTP,METERS,type StoredEvent,useStore} from '@/lib/store'
import {Card,CardHead} from './ui/ui'
export function EventLog(){
 const [days,setDays]=useState(7),[sn,setSn]=useState(''),[rows,setRows]=useState<StoredEvent[]>([]),[state,setState]=useState('Loading events…')
 const bridge=useStore(s=>s.bridge),latest=useStore(s=>s.events[0]?.id)
 useEffect(()=>{
  if(!BRIDGE_HTTP||bridge!=='open'){setState('Telemetry service offline. Stored events are unavailable.');return}
  const controller=new AbortController()
  let timer:ReturnType<typeof setTimeout>
  async function load(){
   try{
    const query=new URLSearchParams({from:String(Date.now()-days*86400000)})
    if(sn)query.set('sn',sn)
    const response=await fetch(`${BRIDGE_HTTP}/api/events?${query}`,{signal:controller.signal,cache:'no-store'})
    if(!response.ok)throw Error('Event history unavailable.')
    const data=await response.json()
    if(!controller.signal.aborted){setRows(data.events);setState(data.events.length?'':'No events in this period.')}
   }catch{if(!controller.signal.aborted)setState('Event history unavailable.')}
   if(!controller.signal.aborted)timer=setTimeout(load,60000)
  }
  void load()
  return()=>{controller.abort();clearTimeout(timer)}
 },[bridge,days,sn,latest])
 return <Card><CardHead title="Recorded events" sub="Persistent MQTT, voltage and counter events"/><div className="mb-4 flex flex-wrap gap-3"><select aria-label="Event period" value={days} onChange={e=>setDays(+e.target.value)} className="rounded border hair bg-s2 p-2"><option value={1}>24 hours</option><option value={7}>7 days</option><option value={30}>30 days</option></select><select aria-label="Event meter" value={sn} onChange={e=>setSn(e.target.value)} className="rounded border hair bg-s2 p-2"><option value="">All meters</option>{METERS.map(m=><option key={m.sn} value={m.sn}>{m.short}</option>)}</select></div>{state?<p className="text-sm text-ink3">{state}</p>:<ol className="max-h-72 space-y-3 overflow-auto text-xs">{rows.map(r=><li key={r.id} className="border-b hair pb-2"><time className="text-ink3">{new Date(r.t).toLocaleString('en-GB',{timeZone:'Asia/Kathmandu'})} NPT</time><b className="ml-2">{METERS.find(m=>m.sn===r.sn)?.short??'Bridge'}</b><p className="mt-1">{r.kind} · {r.detail}</p></li>)}</ol>}</Card>
}
