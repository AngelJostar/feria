export function registerOperations(Alpine) {
 const api=async (url,body)=>{
  const response=await fetch(url,{cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json',...(body?{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content}:{})},...(body?{method:'POST',body:JSON.stringify(body)}:{})});
  const data=await response.json().catch(()=>({}));
  if(!response.ok)throw Error(Object.values(data.errors||{}).flat()[0]||data.error||data.message||'No se pudo completar la solicitud.');
  return data;
 };
 Alpine.data('feriaCosts',()=>({
  data:null,filters:{q:'',from:'',to:'',network:'',stage:'',status:'',payer:''},applied:{},page:1,busy:false,error:'',notice:'',detail:null,form:{},saving:false,detailError:'',generation:0,
  labels:{PENDING:'Por conciliar',CONFIRMED:'Confirmado',NOT_CHARGED:'Sin cargo',WALLET_CREATION:'Creación de billetera',INITIAL_RECEIPT:'Recepción inicial',ETH:'Ethereum Mainnet',BASE:'Base Mainnet',FERIA:'Feria',EXTERNAL:'Emisor externo'},
  date(value){if(!value)return 'Sin registrar';const v=/Z$|[+-][0-9]{2}:[0-9]{2}$/.test(value)?value:value.replace(' ','T')+'Z';return new Date(v).toLocaleString('es-MX',{timeZone:'America/Mexico_City',dateStyle:'medium',timeStyle:'short'});},
  params(){return new URLSearchParams(Object.entries(this.applied).filter(([,v])=>v));},
  async init(){await this.refresh();},
  async refresh(){
   const generation=++this.generation;this.busy=true;this.error='';
   const params=this.params();params.set('page',this.page);params.set('pageSize','50');
   try{const data=await api('/api/admin/operating-costs?'+params);if(generation===this.generation)this.data=data;}
   catch(e){if(generation===this.generation)this.error=e.message;}
   finally{if(generation===this.generation)this.busy=false;}
  },
  async apply(){this.applied={...this.filters};this.page=1;await this.refresh();},
  async clear(){Object.keys(this.filters).forEach(k=>this.filters[k]='');await this.apply();},
  async sync(){if(this.busy)return;this.busy=true;this.error='';this.notice='';try{const r=await api('/api/admin/operating-costs',{action:'sync'});this.notice=r.created?r.created+' registros nuevos incorporados.':'Consulta terminada. No se encontraron registros nuevos.';await this.refresh();}catch(e){this.error=e.message;}finally{this.busy=false;}},
  async open(id){
   this.detail=null;this.detailError='';this.$refs.detail.showModal();
   try{this.detail=await api('/api/admin/operating-costs?id='+encodeURIComponent(id));const r=this.detail.row;this.form={action:'reconcile',id:r.id,version:r.version,requestId:crypto.randomUUID(),payer:r.payer,status:r.feeStatus,currency:r.costCurrency||'',amount:r.costAmount??'',evidence:r.evidence,fxRate:r.fxRate||'',fxSource:r.fxSource||'',fxAt:r.fxAt?this.dateInput(r.fxAt):''};}
   catch(e){this.detailError=e.message;}
  },
  dateInput(v){return v.replace(' ','T').replace(/Z$/,'').slice(0,16);},
  async reconcile(){
   if(this.saving)return;this.saving=true;this.detailError='';
   const body={...this.form};['currency','amount','fxRate','fxSource','fxAt'].forEach(k=>{if(body[k]==='')body[k]=null;});
   if(body.fxAt)body.fxAt+=':00Z';
   try{this.detail=await api('/api/admin/operating-costs',body);this.notice='Conciliación guardada con su evidencia e historial.';this.$refs.detail.close();await this.refresh();}
   catch(e){this.detailError=e.message;}
   finally{this.saving=false;}
  },
  async exportCsv(){
   this.error='';this.busy=true;
   try{const p=this.params();p.set('format','csv');const r=await fetch('/api/admin/operating-costs?'+p,{headers:{Accept:'text/csv'},credentials:'same-origin',cache:'no-store'});if(!r.ok)throw Error('No se pudo exportar el archivo.');const url=URL.createObjectURL(await r.blob());const a=document.createElement('a');a.href=url;a.download='feria-costos-operativos.csv';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);}
   catch(e){this.error=e.message;}finally{this.busy=false;}
  }
 }));
 Alpine.data('feriaOperationalSecurity',()=>({
  data:null,error:'',busy:false,
  async init(){await this.refresh();},
  async refresh(){this.busy=true;this.error='';try{this.data=await api('/api/admin/security');}catch(e){this.error=e.message;}finally{this.busy=false;}}
 }));
}

