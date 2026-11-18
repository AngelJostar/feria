export function registerBusiness(Alpine){
 async function api(path,body){
  const r=await fetch(path,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json',...(body?{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content}:{})},...(body?{method:'POST',body:JSON.stringify(body)}:{})});
  const data=await r.json().catch(()=>({}));if(!r.ok){const e=new Error(Object.values(data.errors||{}).flat()[0]||data.message||data.error||'No se pudo completar la solicitud.');e.status=r.status;throw e;}return data;
 }
 const date=v=>new Date(v.replace(' ','T')+(/Z$|[+-][0-9]{2}:[0-9]{2}$/.test(v)?'':'Z')).toLocaleString('es-MX',{timeZone:'America/Mexico_City'});
 Alpine.data('feriaBusiness',()=>({
  data:null,name:'',network:'base-mainnet',busy:false,error:'',notice:'',draft:{},selected:null,locked:false,pending:null,
  labels:{OPEN:'Listo para pagar',PENDING:'Pago en proceso',PAID:'Pagado',FAILED:'Pago sin completar',CANCELLED:'Cancelado',EXPIRED:'Vencido'},date,
  async init(){await this.refresh();},
  async refresh(){this.busy=true;this.error='';try{this.data=await api('/api/merchant');}catch(e){this.error=e.message;}finally{this.busy=false;}},
  async profile(){if(this.busy)return;this.busy=true;this.error='';try{this.data=await api('/api/merchant',{action:'profile',name:this.name});}catch(e){this.error=e.message;}finally{this.busy=false;}},
  openCreate(){if(!this.pending){this.draft={concept:'',amount:''};this.locked=false;}this.error='';this.$refs.create.showModal();},
  async createOrder(){
   if(this.busy)return;this.busy=true;this.error='';
   if(!this.pending)this.pending={action:'create',key:crypto.randomUUID(),concept:this.draft.concept,amount:this.draft.amount,network:this.network,asset:this.network==='base-mainnet'?'USDC':'USDT'};
   this.locked=true;
   try{const r=await api('/api/merchant',this.pending);this.pending=null;this.locked=false;this.$refs.create.close();await this.refresh();this.selected=r.order;this.$refs.order.showModal();}
   catch(e){this.error=e.message;if(e.status===422||e.status===409){this.pending=null;this.locked=false;}}
   finally{this.busy=false;}
  },
  link(){return this.selected?location.origin+'/pagar/'+this.selected.id:'';},
  async copy(){try{await navigator.clipboard.writeText(this.link());this.notice='Enlace copiado.';}catch{this.error='Selecciona el enlace para copiarlo.';}},
  async cancel(){if(this.busy)return;this.busy=true;this.error='';try{this.data=await api('/api/merchant',{action:'cancel',id:this.selected.id});this.selected=this.data.orders.find(o=>o.id===this.selected.id);this.notice='Cobro cancelado.';}catch(e){this.error=e.message;}finally{this.busy=false;}}
 }));
 Alpine.data('feriaWallet',()=>({
  data:null,network:'base-mainnet',busy:false,error:'',notice:'',generation:0,date,consent:false,
  async init(){await this.load();},
  async load(){const g=++this.generation;this.busy=true;this.error='';this.notice='';this.data=null;try{const d=await api('/api/customer/wallet?network='+this.network);if(g===this.generation)this.data=d;}catch(e){if(g===this.generation)this.error=e.message;}finally{if(g===this.generation)this.busy=false;}},
  async provision(){if(this.busy||!this.consent)return;this.busy=true;this.error='';this.notice='';try{this.data=await api('/api/customer/wallet',{action:'provision',network:this.network,confirmedMainnet:true});this.notice='Tu billetera está creada y verificada.';}catch(e){this.error=e.message;try{this.data=await api('/api/customer/wallet?network='+this.network);}catch{}}finally{this.busy=false;}},
  async refreshBalance(){if(this.busy)return;const g=this.generation;this.busy=true;this.error='';this.notice='';try{const d=await api('/api/customer/wallet',{action:'balance',network:this.network});if(g===this.generation){this.data=d;this.notice='Billetera verificada y lectura de saldo actualizada.';}}catch(e){if(g===this.generation)this.error=e.message;}finally{if(g===this.generation)this.busy=false;}},
  async copy(){try{await navigator.clipboard.writeText(this.data.wallet.address);this.notice='Dirección copiada.';}catch{this.error='Selecciona la dirección completa para copiarla.';}}
 }));
}

