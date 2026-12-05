import {useState} from 'react'
import {Link} from 'react-router-dom'
import {leads,teams,type Person} from './people.data'
import './lab.css'
function Portrait({person}:{person:Person}){
 const [failed,setFailed]=useState(false)
 const initials=person.name.replace(/^(Prof\. |Dr\. |Mr\. |Ms\. |Er\. )+/g,'').split(' ').filter(Boolean).map(n=>n[0]).slice(0,2).join('')
 return <div className="lab-portrait">{failed?<span aria-label={`Portrait unavailable for ${person.name}`}>{initials}</span>:<img src={`${import.meta.env.BASE_URL}people/${encodeURIComponent(person.image)}`} alt={person.name} loading="lazy" decoding="async" width={240} height={270} onError={()=>setFailed(true)}/>}</div>
}
function ProfileLink({name,url}:{name:string;url:string}){
 const facebook=new URL(url).hostname==='www.facebook.com'
 const network=facebook?'Facebook':'LinkedIn'
 return <a className="lab-profile" href={url} target="_blank" rel="noopener noreferrer" aria-label={name+' on '+network} title={name+' on '+network}><span aria-hidden="true">{facebook?'f':'in'}</span></a>
}
function PersonCard({person}:{person:Person}){return <article className="lab-person"><Portrait person={person}/><div className="lab-person-copy"><span className="lab-role">{person.role}</span><div className="lab-person-name"><h3>{person.name}</h3><ProfileLink name={person.name} url={person.profile}/></div><p>{person.affiliation}</p></div></article>}
export default function PeoplePage(){return <div className="workspace-content lab-page page-enter"><header className="lab-intro"><div><p className="lab-kicker">Kathmandu University</p><div className="lab-person-name"><h2>Our people</h2><ProfileLink name="Grid Modernization Laboratory (GML)" url="https://www.linkedin.com/company/grid-modernization-laboratory-gml/posts/?feedView=all"/></div><p>Faculty and student researchers working on Nepal's power systems.</p></div><Link className="console-button" to="/about">About the laboratory</Link></header><section className="lab-section" aria-labelledby="lab-advisors"><div className="lab-section-heading"><h2 id="lab-advisors">Lab lead</h2><a href="https://gmlab.ku.edu.np/People.html" target="_blank" rel="noreferrer">Official directory ↗</a></div><div className="lab-people-grid">{leads.map(p=><PersonCard person={p} key={p.name}/>)}</div></section><section className="lab-section" aria-labelledby="project-members"><div className="lab-section-heading"><h2 id="project-members">Project teams &amp; members</h2></div><div className="lab-people-grid">{teams.flatMap(team=>team.members.map(p=><PersonCard person={p} key={p.name}/>))}</div></section></div>}
