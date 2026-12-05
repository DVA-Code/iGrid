export interface Person {name:string;role:string;affiliation:string;image:string;profile:string}
const person=(name:string,role:string,affiliation:string,image:string,profile:string):Person=>({name,role,affiliation,image,profile})
export const leads:Person[]=[
 person('Dr. Samundra Gurung','Lab Lead','Assistant Professor, Kathmandu University','Samundra-Gurung.jpg','https://www.linkedin.com/in/samundra-gurung-phd-70323a75/'),
]
const ug='Undergraduate EEE, Kathmandu University'
export const teams:{id:string;name:string;period:string;members:Person[]}[]=[
 {id:'igrid',name:'IGrid project team',period:'May 2025 – April 2026',members:[
 person('Saujan Prakash Niroula','Research Assistant Intern',ug,'Saujan-Niraula.jpeg','https://www.linkedin.com/in/sauzanniraula/'),
 person('Shirish Khadka','Research Assistant Intern',ug,'Shrish-Khadka.jpg','https://www.facebook.com/seerish.khadka.1'),
 person('Sakchhyam Sharma','Research Assistant Intern',ug,'Sakchyam-Sharma.jpg','https://www.facebook.com/sharmasakchhyam'),
 person('Ronen Acharya','Research Assistant Intern',ug,'Ronen-Acharya.jpeg','https://www.linkedin.com/in/r-ac/'),
 person('Shubham Bhandari','Research Assistant Intern',ug,'Shubham_Photo.jpg','https://www.linkedin.com/in/shubham-bhandari-b5088321b/')]},
]
