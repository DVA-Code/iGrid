export interface Person {name:string;role:string;affiliation:string;image:string}
const person=(name:string,role:string,affiliation:string,image:string):Person=>({name,role,affiliation,image})
export const leads:Person[]=[
 person('Dr. Samundra Gurung','Lab Lead','Assistant Professor, Kathmandu University','Samundra-Gurung.jpg'),
]
const ug='Undergraduate EEE, Kathmandu University'
export const teams:{id:string;name:string;period:string;members:Person[]}[]=[
 {id:'igrid',name:'IGrid project team',period:'May 2025 – April 2026',members:[
 person('Saujan Prakash Niroula','Research Assistant Intern',ug,'Saujan-Niraula.jpeg'),
 person('Shirish Khadka','Research Assistant Intern',ug,'Shrish-Khadka.jpg'),
 person('Sakhchyam Sharma','Research Assistant Intern',ug,'Sakchyam-Sharma.jpg'),
 person('Ronnen Acharya','Research Assistant Intern',ug,'Ronen-Acharya.jpeg'),
 person('Shubham Bhandari','Research Assistant Intern',ug,'Shubham_Photo.jpg')]},
]
