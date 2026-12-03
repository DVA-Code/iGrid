import {type ReactNode,useEffect} from 'react'
import {Link,NavLink,Navigate,useLocation,useParams} from 'react-router-dom'
import {PROJECTS,type ProjectDef} from '@/lib/projects.config'
import {METERS,meterStatus,useStore,connectionReason} from '@/lib/store'
import {IconMoon,IconSun,Logo,PROJECT_ICON} from './ui/icons'
import {Icon} from './ui/symbols'

function NepalFlag() {
 return <svg className="nepal-flag" width="25" height="32" viewBox="0 0 40 50" role="img" aria-label="Flag of Nepal">
  <path d="M2 2 L36 25 H18 L37 47 H2 Z" fill="#dc143c" stroke="#17378a" strokeWidth="2.2"/>
  <g fill="white">
   <polygon points="11.0,13.6 12.0,15.1 13.8,14.7 13.4,16.5 14.9,17.5 13.4,18.5 13.8,20.3 12.0,19.9 11.0,21.4 10.0,19.9 8.2,20.3 8.6,18.5 7.1,17.5 8.6,16.5 8.2,14.7 10.0,15.1"/>
   <path d="M5.5 15 Q11 23 16.5 15 A5.6 6.6 0 0 1 5.5 15Z"/>
   <polygon points="12.0,29.6 13.1,31.9 15.2,30.5 15.0,33.0 17.5,32.8 16.1,34.9 18.4,36.0 16.1,37.1 17.5,39.2 15.0,39.0 15.2,41.5 13.1,40.1 12.0,42.4 10.9,40.1 8.8,41.5 9.0,39.0 6.5,39.2 7.9,37.1 5.6,36.0 7.9,34.9 6.5,32.8 9.0,33.0 8.8,30.5 10.9,31.9"/>
  </g>
 </svg>
}
function ResearchStrip({paused,onToggle,now}:{paused:boolean;onToggle:()=>void;now:number}){
 const items=['Energy analytics','Transformer thermal','Live grid map']
 return <div className="research-strip"><div className="strip-window" role="group" aria-label={['Grid Modernization Laboratory', ...items].join(' · ')}><div className={`strip-track ${paused?'is-paused':''}`}>{[0,1].map(copy=><div className="strip-copy" key={copy} aria-hidden={copy === 1 || undefined}><span className="strip-brands"><Logo height={25} plate/><img src={`${import.meta.env.BASE_URL}ku-logo.png`} width={34} height={34} alt="Kathmandu University"/></span><span className="strip-funding"><a href="https://rdi.ku.edu.np/" tabIndex={copy === 0 ? 0 : -1}>Funded by RDI, Kathmandu University</a><i/></span>{items.map(item=><span key={item}>{item}<i/></span>)}</div>)}</div></div><div className="strip-clock"><NepalFlag/><time dateTime={new Date(now).toISOString()}>{new Date(now).toLocaleTimeString('en-US',{timeZone:'Asia/Kathmandu',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:true})}</time><span>NPT</span></div><button className="strip-pause" onClick={onToggle} aria-label={paused?'Resume animations':'Pause animations'} aria-pressed={paused}><Icon name={paused?'play_arrow':'pause'} size={18}/></button></div>
}
export function AppFrame({children}:{children:ReactNode}){
 const s=useStore(),{pathname}=useLocation(),project=PROJECTS.find(p=>pathname.startsWith(p.route)),live=METERS.filter(m=>meterStatus(s,m.sn)==='LIVE').length
 useEffect(()=>{window.scrollTo({top:0,behavior:'instant' as ScrollBehavior})},[pathname])
 return <div className="control-room"><ResearchStrip paused={s.reducedMotion} onToggle={s.toggleMotion} now={s.now}/>
 <aside className="workspace-rail"><Link to="/" className="rail-brand" aria-label="GML workspace"><Logo height={46}/></Link><div className="rail-label">Research projects</div><nav aria-label="Main navigation"><NavLink to="/" end title="Workspace"><Icon name="hub" size={23}/><span>Workspace</span></NavLink>{PROJECTS.map(p=>{const I=PROJECT_ICON[p.id];return <NavLink key={p.id} to={p.route} title={p.label}><I width={23}/><span>{p.label}</span></NavLink>})}</nav><div className="rail-bottom"><div className="rail-connection"><span className={`signal-dot ${live?'on':''}`}/><b>{live}/7</b> meters live</div><p>Kathmandu University<br/>Dhulikhel, Nepal</p></div></aside>
 <div className="workspace-body"><header className="workspace-header"><div><span className="header-path">GRID Modernization Laboratory research</span><h1>{project?.label??(pathname==='/about'?'About the laboratory':pathname==='/people'?'People':'Research workspace')}</h1></div><div className="workspace-tools"><nav className="institution-nav" aria-label="Laboratory information"><NavLink to="/about">About</NavLink><NavLink to="/people">People</NavLink></nav><button aria-label={`Use ${s.theme==='dark'?'light':'dark'} theme`} className="tool-button theme-control" onClick={()=>s.setTheme(s.theme==='dark'?'light':'dark')}>{s.theme==='dark'?<IconSun width={21}/>:<IconMoon width={21}/>}<span>{s.theme==='dark'?'Light':'Dark'}</span></button></div></header>
 <div className="telemetry-bar"><span className={`signal-dot ${live?'on':''}`}/><b>{s.adapter==='demo'?'Demonstration':live?'Meters connected':'No live telemetry'}</b><span className="telemetry-reason">{s.adapter==='demo'?'Synthetic inputs selected':live?`${live} meters sending recent readings`:connectionReason(s,METERS[0].sn)}</span><label className="source-switch"><span>Source</span><select aria-label="Data source" value={s.adapter} onChange={e=>s.setSource(e.target.value as 'mqtt'|'demo')}><option value="mqtt">Live MQTT</option><option value="demo">Demo dataset</option></select></label></div>
 <main id="main" tabIndex={-1}>{children}</main>
 <footer className="workspace-footer"><Link className="footer-logo" to="/" aria-label="GML workspace"><Logo height={60} plate/></Link><div className="footer-about"><h2>Grid Modernization Laboratory, Kathmandu University</h2><p>Research at Kathmandu University on smart power systems, digital substations and renewable energy integration. Developing analysis tools and prototypes to strengthen Nepal’s power grid.</p><a href="https://gmlab.ku.edu.np/" target="_blank" rel="noreferrer">About the laboratory <span aria-hidden="true">↗</span></a></div><div className="footer-contact"><nav className="footer-nav" aria-label="Laboratory footer"><Link to="/about">About GML</Link><Link to="/people">People</Link></nav><strong>Kathmandu University</strong><span>Dhulikhel, Nepal</span><a href="mailto:gmlab@ku.edu.np">gmlab@ku.edu.np</a></div><p className="footer-credit">System designed and built by Saujan Prakash Niroula, Research Assistant Intern</p></footer></div></div>
}
export function PageBand({title,sub,children}:{crumbs:string[];title:string;sub?:string;accent?:string;children?:ReactNode}){return <div className="workspace-page-heading"><div><h2>{title}</h2>{sub&&<p>{sub}</p>}</div>{children}</div>}
export function ProjectLayout({project,render}:{project:ProjectDef;render:(s:string)=>ReactNode}){
 const {section}=useParams(),current=project.sections.find(s=>s.id===section)?.id??project.sections[0]?.id??''
 if(section&&!project.sections.some(s=>s.id===section))return <Navigate to={`${project.route}/${current}`} replace/>
 return <div><PageBand crumbs={[]} title={project.concept} sub={project.summary}/><nav className="workspace-tabs" aria-label={`${project.label} sections`}>{project.sections.map(s=><NavLink key={s.id} to={`${project.route}/${s.id}`} className={s.id===current?'selected':''}>{s.label}</NavLink>)}</nav><div key={`${project.id}/${current}`} className="workspace-content page-enter">{render(current)}</div></div>
}
