import fs from "node:fs/promises";
import path from "node:path";
import { pathToFileURL } from "node:url";

const runtime = "C:/Program Files/WindowsApps/OpenAI.CodexPrimaryRuntime.v26-1123-915-0_26.1123.915.0_x64__3k8sg7r9htsxt/dependencies/node/node_modules/@oai/artifact-tool/dist/artifact_tool.mjs";
const { Presentation, PresentationFile } = await import(pathToFileURL(runtime).href);
const root = "C:/Users/HP/Desktop/fragrance flair";
const build = path.join(root, "presentations/.build");
const W = 1280, H = 720;
const imageAssets = {};
for (const file of ["hero.jpg","closing.jpg","tharwah.jpg","philos.jpg","khamrah.jpg"]) imageAssets[file] = new Uint8Array(await fs.readFile(path.join(build,file)));
imageAssets.logo = new Uint8Array(await fs.readFile(path.join(root,"img/white ff logo with full name.jpg")));
// These are the exact palette values and font families used in the storefront and CRM CSS.
const C = {plum:"#17101d",plum2:"#24152d",plum3:"#160f1c",cream:"#f7f2ec",white:"#fffdfa",violet:"#8e5a9d",lilac:"#d7b9df",muted:"#c7b8cb",ink:"#211629",body:"#786f7b",line:"#e8dfe8",pale:"#f3eaf5"};
const SERIF="Playfair Display", SANS="DM Sans";
const TOTAL_SLIDES=16;
const deck=Presentation.create({slideSize:{width:W,height:H}});

function box(slide,x,y,w,h,fill,opts={}) {
  return slide.shapes.add({geometry:opts.geometry||"rect",name:opts.name,position:{left:x,top:y,width:w,height:h},fill:fill??"none",line:{style:"solid",fill:opts.stroke??"none",width:opts.stroke?(opts.strokeWidth??1):0},...(opts.radius?{borderRadius:opts.radius}:{})});
}
function text(slide,value,x,y,w,h,size,color,opt={}) {
  const s=slide.shapes.add({geometry:"textbox",name:opt.name,position:{left:x,top:y,width:w,height:h},fill:"none",line:{style:"solid",fill:"none",width:0}});
  s.text=value;
  s.text.style={typeface:opt.font||SANS,fontSize:String(size)+"pt",color,bold:!!opt.bold,italic:!!opt.italic,alignment:opt.align||"left",verticalAlignment:opt.valign||"middle",wrap:"square",insets:0};
  return s;
}
function rule(slide,x,y,w,color=C.violet,h=2){box(slide,x,y,w,h,color);}
function image(slide,filename,x,y,w,h,fit="cover",alt="Fragrance Flair product image") {
  slide.images.add({blob:imageAssets[filename],contentType:"image/jpeg",alt,fit,position:{left:x,top:y,width:w,height:h},geometry:"roundRect",borderRadius:12});
}
function productImage(slide,filename,x,y,w,h,alt) {
  slide.images.add({blob:imageAssets[filename],contentType:"image/jpeg",alt,fit:"contain",position:{left:x,top:y,width:w,height:h}});
}
function footer(slide,n,dark=false) {
  const color=dark?C.muted:C.body;
  rule(slide,64,666,1152,dark?C.plum2:C.line,1);
  text(slide,"FRAGRANCE FLAIR  ·  PROJECT PRESENTATION",64,675,700,20,8,color,{bold:true});
  text(slide,String(n).padStart(2,"0")+" / "+TOTAL_SLIDES,1086,674,130,22,9,color,{align:"right"});
}
function base(n,title,kicker,dark=false,sub="") {
  const slide=deck.slides.add(); slide.background.fill=dark?C.plum:C.cream;
  text(slide,kicker.toUpperCase(),64,40,800,22,10,dark?C.lilac:C.violet,{bold:true});
  text(slide,title,64,72,1120,72,31,dark?C.cream:C.ink,{font:SERIF});
  if(sub) text(slide,sub,64,148,1080,42,14,dark?C.muted:C.body);
  footer(slide,n,dark); return slide;
}
function label(slide,value,x,y,w,dark=false){text(slide,value.toUpperCase(),x,y,w,20,9,dark?C.lilac:C.violet,{bold:true});}
function row(slide,n,heading,desc,x,y,w,dark=false) {
  text(slide,n,x,y,42,26,11,C.violet,{bold:true});
  text(slide,heading,x+54,y,w-54,28,16,dark?C.cream:C.ink,{bold:true});
  text(slide,desc,x+54,y+30,w-54,50,12,dark?C.muted:C.body);
}
function arrow(slide,x,y,w=46,color=C.violet) {
  box(slide,x,y,w,3,color);
  slide.shapes.add({geometry:"rightArrow",position:{left:x+w-13,top:y-7,width:16,height:17},fill:color,line:{style:"solid",fill:"none",width:0}});
}

// 01 — Editorial cover using a fragrance photograph from the project assets.
{
 const s=deck.slides.add(); s.background.fill=C.plum; box(s,0,0,13,H,C.violet);
 text(s,"FRAGRANCE",66,78,650,70,42,C.cream,{font:SERIF});
 text(s,"FLAIR",66,143,650,82,52,C.cream,{font:SERIF,italic:true});
 rule(s,68,247,104,C.violet,3);
 text(s,"A fragrance e-commerce storefront\nand customer relationship system",68,278,570,104,20,C.muted);
 text(s,"PROJECT PRESENTATION",68,435,520,28,11,C.lilac,{bold:true});
 text(s,"Presented by:  [Your Name]",68,482,480,30,14,C.cream);
 text(s,"Fragrance commerce, connected to customer care.",68,556,540,36,13,C.muted,{italic:true});
 image(s,"hero.jpg",700,0,580,H,"cover","Elegant perfume bottle from the Fragrance Flair project image collection");
 box(s,680,0,20,H,C.plum);
 text(s,"FRAGRANCE FLAIR",68,664,420,20,9,C.muted,{bold:true});
 text(s,"01 / 15",1120,664,96,20,9,C.muted,{align:"right"});
}
// 02 — Business problem.
{
 const s=base(2,"The business problem","01  ·  Business problem",false,"A fragrance sale depends on good guidance before purchase and clear follow-through after it.");
 text(s,"When customer details live across chats, notes and spreadsheets, follow-up becomes difficult to track.",64,216,530,142,25,C.ink,{font:SERIF});
 rule(s,64,383,78,C.violet,3);
 row(s,"01","Enquiries get scattered","Questions can be separated from the customer and the product they asked about.",660,218,548);
 row(s,"02","Quotations are hard to follow","Staff need a clear record of what was quoted and whether the customer accepted it.",660,333,548);
 row(s,"03","Order updates lack one view","Product payment, delivery charges and fulfilment updates need distinct records.",660,448,548);
 text(s,"The result: missed context, repeated work and an uneven customer experience.",64,510,515,76,14,C.body);
}
// 03 — Proposed solution.
{
 const s=base(3,"One experience for customers and staff","02  ·  Proposed solution",true,"The storefront captures customer intent; the CRM gives the team a shared place to manage the relationship.");
 box(s,64,230,500,298,C.plum2,{radius:10}); label(s,"Customer storefront",94,254,400,true);
 text(s,"Discover.\nAsk. Order.",94,290,410,100,27,C.cream,{font:SERIF});
 text(s,"Products and categories · accounts · enquiries\nquotes · orders · messages · delivery details",94,424,430,64,13,C.muted);
 box(s,716,230,500,298,C.plum2,{radius:10}); label(s,"CRM workspace",746,254,400,true);
 text(s,"Understand.\nRespond. Follow through.",746,290,420,104,26,C.cream,{font:SERIF});
 text(s,"Customer records · enquiry assignment · email replies\norders · delivery fees · payment records · follow-ups",746,424,430,66,13,C.muted);
 arrow(s,590,370,78,C.violet);
 text(s,"Shared PHP + MySQL/MariaDB application",320,574,640,26,13,C.lilac,{bold:true,align:"center"});
}
// 04 — Customer journey.
{
 const s=base(4,"A customer journey, end to end","03  ·  Customer journey",false,"Illustrative example only — it does not represent a real customer or order.");
 productImage(s,"tharwah.jpg",64,210,270,360,"Tharwah Gold perfume product image from the project catalogue");
 label(s,"Example fragrance",78,578,250); text(s,"Tharwah Gold",78,601,260,30,16,C.ink,{bold:true});
 const xs=[396,596,796,996];
 const items=[["01","Discover","Browse a fragrance and its product details."],["02","Enquire","Ask a question; staff reply through the CRM."],["03","Order","Accept a quotation and submit the order."],["04","Track","See order status and separate payment updates."]];
 items.forEach((a,i)=>{box(s,xs[i],242,154,4,C.violet);text(s,a[0],xs[i],265,46,24,10,C.violet,{bold:true});text(s,a[1],xs[i],301,164,33,17,C.ink,{font:SERIF});text(s,a[2],xs[i],350,162,90,12,C.body);if(i<3)arrow(s,xs[i]+164,245,28,C.violet);});
 text(s,"The account keeps the customer’s order and accepted replies available after sign-in.",396,496,720,58,14,C.body,{italic:true});
}
// 05 — Aim and objectives.
{
 const s=base(5,"Project aim and objectives","04  ·  Aim & objectives",false,"Build a practical customer and order-management system around a fragrance retailer.");
 text(s,"Aim",64,220,170,26,10,C.violet,{bold:true});
 text(s,"Bring browsing, customer support and order handling into a connected workflow.",64,258,430,112,24,C.ink,{font:SERIF});
 rule(s,64,402,88,C.violet,3);
 row(s,"01","Keep customer context","Maintain customer profiles, product interests, enquiries and interactions.",578,218,610);
 row(s,"02","Make work visible","Assign enquiries and orders and keep next steps easy to find.",578,339,610);
 row(s,"03","Separate money flows","Show product payment separately from delivery fee and transfer confirmation.",578,460,610);
 text(s,"Users",64,503,100,24,10,C.violet,{bold:true});
 text(s,"Customers  ·  administrators  ·  managers  ·  staff",64,536,430,44,14,C.body);
}
// 06 — Storefront.
{
 const s=base(6,"Frontend: the customer storefront","05  ·  Storefront",true,"A responsive product journey, from browsing to an account-based order history.");
 productImage(s,"philos.jpg",72,222,238,338,"Philos Messenger product image from the Fragrance Flair catalogue");
 productImage(s,"khamrah.jpg",338,222,238,338,"Khamrah perfume product image from the Fragrance Flair catalogue");
 label(s,"Product imagery from the project",72,569,500,true);
 row(s,"01","Browse and compare","Category pages, search and dedicated product details.",660,223,548,true);
 row(s,"02","Purchase with an account","Cart, registration/login, address details and quotation-based order request.",660,335,548,true);
 row(s,"03","Stay informed","Profile, saved addresses, order history and accepted enquiry email replies.",660,447,548,true);
 text(s,"Product cards use catalogue data; images here are original project assets, not mock interface screenshots.",660,570,530,42,10,C.muted);
}
// 07 — CRM.
{
 const s=base(7,"Backend: CRM and administration","06  ·  CRM & administration",false,"Role-based workspaces support day-to-day customer care and order coordination.");
 const cols=[{x:64,n:"01",title:"Customer records",body:"Profiles, categories, contact details and product interests."},{x:466,n:"02",title:"Enquiry desk",body:"Assign, track status, keep internal notes and send customer email replies."},{x:868,n:"03",title:"Order operations",body:"Allocate orders, update workflow status, set delivery fee and review payment records."}];
 cols.forEach((c)=>{text(s,c.n,c.x,232,50,26,11,C.violet,{bold:true});rule(s,c.x,271,300,C.violet,2);text(s,c.title,c.x,296,320,42,20,C.ink,{font:SERIF});text(s,c.body,c.x,355,318,100,14,C.body);});
 text(s,"Administrators and managers oversee records and allocation; staff work within assigned queues.",64,518,850,40,14,C.body);
 text(s,"The project also includes interaction logs and scheduled follow-ups.",64,577,850,28,12,C.violet,{bold:true});
}
// 08 — Editable system workflow.
{
 const s=base(8,"How information moves through the system","07  ·  System workflow",true,"The customer and CRM use the same application data, with server-side checks between browser and database.");
 const nodes=[{x:64,w:238,head:"CUSTOMER",body:"Storefront\nHTML · CSS · JavaScript"},{x:354,w:238,head:"APPLICATION",body:"Core PHP\nsessions · prepared statements"},{x:644,w:238,head:"DATABASE",body:"MySQL / MariaDB\ncustomers · orders · messages"},{x:934,w:282,head:"CRM TEAM",body:"Admin · manager · staff\nassigned queues and follow-up"}];
 nodes.forEach((n,i)=>{box(s,n.x,282,n.w,166,C.plum2,{radius:8});label(s,n.head,n.x+18,300,n.w-36,true);text(s,n.body,n.x+18,340,n.w-36,78,15,C.cream,{font:SERIF});if(i<nodes.length-1)arrow(s,n.x+n.w+8,361,40,C.violet);});
 box(s,328,498,304,66,C.plum3,{radius:6});text(s,"Brevo · transactional enquiry replies",344,516,272,30,12,C.cream,{bold:true,align:"center"});
 box(s,650,498,300,66,C.plum3,{radius:6});text(s,"Paystack · product-payment integration",666,516,270,30,12,C.cream,{bold:true,align:"center"});
 text(s,"Provider acceptance / verification is handled server-side; external delivery or transaction testing remains a separate check.",250,589,780,38,10,C.muted,{align:"center"});
}
// 09 — Orders and payment.
{
 const s=base(9,"Orders and payments are kept distinct","08  ·  Order & payment management",false,"The customer sees the product amount clearly while the team confirms delivery pricing separately.");
 const steps=[["01","Accepted quotation","Valid for 48 hours under the current policy."],["02","Product payment","Paystack integration charges the saved product amount only."],["03","Delivery fee","Staff enter the fee and saved subtotal + fee becomes the final total."],["04","Transfer confirmation","Staff confirm receipt after checking the bank account."]];
 steps.forEach((a,i)=>{const x=64+i*300; text(s,a[0],x,235,44,24,10,C.violet,{bold:true});rule(s,x,272,244,C.line,1);text(s,a[1],x,295,254,45,16,C.ink,{font:SERIF});text(s,a[2],x,354,244,94,12,C.body);if(i<3)arrow(s,x+254,274,34,C.violet);});
 box(s,64,514,1152,82,C.pale,{radius:6});text(s,"Payment boundary",86,529,190,26,10,C.violet,{bold:true});
 text(s,"Product payment does not settle delivery. Delivery confirmation does not change product payment or order status.",86,558,1084,28,13,C.ink);
 text(s,"Paystack transaction testing with test credentials is still pending. No live payment is claimed.",64,613,1120,24,11,C.violet,{bold:true});
}
// 10 — Technology stack.
{
 const s=base(10,"Technology stack","09  ·  Technology",true,"The application uses a conventional, explainable web stack suited to the school project.");
 const rows=[["INTERFACE","HTML · CSS · JavaScript · Bootstrap 5"],["SERVER","Core PHP · sessions · PDO prepared statements"],["DATA","MySQL / MariaDB · relational tables and order snapshots"],["CUSTOMER EMAIL","Brevo transactional email API for enquiry replies"],["PRODUCT PAYMENT","Paystack integration; real test-mode transaction remains unverified"]];
 rows.forEach((r,i)=>{const y=228+i*72;text(s,r[0],72,y,208,24,10,C.lilac,{bold:true});rule(s,292,y+10,38,C.violet,2);text(s,r[1],356,y-1,810,44,17,C.cream,{font:SANS});});
 text(s,"Deployment target: InfinityFree. Live hosting verification and final project URL remain to be completed.",72,598,1080,38,12,C.muted);
}
// 11 — Actual database structures.
{
 const s=base(11,"Database design: connected records","10  ·  Database",false,"The schema stores customer relationships, order snapshots and payment evidence separately.");
 const boxes=[{x:64,y:250,w:252,h:96,t:"customers\ncustomer_accounts"},{x:64,y:402,w:252,h:96,t:"inquiries\ninquiry_messages"},{x:482,y:250,w:270,h:96,t:"orders\norder_items"},{x:482,y:402,w:270,h:96,t:"interactions\nfollow_ups"},{x:922,y:250,w:294,h:96,t:"payment_transactions\norder_delivery_payment_confirmations"},{x:922,y:402,w:294,h:96,t:"admin_users\norder_payment_review_audit"}];
 boxes.forEach((b)=>{box(s,b.x,b.y,b.w,b.h,C.white,{stroke:C.line,radius:6});text(s,b.t,b.x+16,b.y+14,b.w-32,b.h-28,b.x>=900?10:14,C.ink,{font:SERIF,bold:true,align:"center"});});
 arrow(s,344,292,112,C.violet);arrow(s,344,444,112,C.violet);arrow(s,790,292,100,C.violet);arrow(s,790,444,100,C.violet);
 text(s,"Customer ownership",342,263,128,22,9,C.violet,{bold:true,align:"center"});text(s,"Assigned work",342,416,128,22,9,C.violet,{bold:true,align:"center"});
 text(s,"Order/payment history",782,263,128,22,9,C.violet,{bold:true,align:"center"});text(s,"Staff decisions",782,416,128,22,9,C.violet,{bold:true,align:"center"});
 text(s,"Key idea: saved order items keep product names and prices as order-time snapshots.",64,554,1100,36,13,C.body,{italic:true});
}
// 12 — Security.
{
 const s=base(12,"Security and reliability","11  ·  Security",true,"Trust depends on enforcing ownership and financial rules on the server, not the browser.");
 const left=[["01","Session authentication","Customer and CRM access require server-side sessions."],["02","Role and assignment checks","CRM actions enforce role and assigned-order permissions."],["03","Prepared database access","PDO prepared statements protect input-bound queries."]];
 const right=[["04","CSRF and validation","Sensitive actions validate requests and submitted values."],["05","Server-side payment checks","Saved order amounts and provider verification drive payment state."],["06","Separate audit records","Delivery and payment-review decisions retain actor and time."]];
 left.forEach((r,i)=>row(s,r[0],r[1],r[2],70,220+i*122,520,true));
 right.forEach((r,i)=>row(s,r[0],r[1],r[2],666,220+i*122,540,true));
 text(s,"A browser redirect alone is not evidence that a payment succeeded.",70,602,1100,28,12,C.lilac,{italic:true});
}
// 13 — Demonstration sequence.
{
 const s=base(13,"Live system demonstration","12  ·  Demonstration",false,"A clear sequence lets the examiner follow the customer journey and then inspect CRM records.");
 const demos=[["01","Storefront","Browse a category and open a product detail page."],["02","Customer account","Register or sign in; review profile and delivery address."],["03","Support","Submit a test enquiry and view accepted email replies."],["04","CRM workspace","Show assignment, staff response, order queue and delivery-fee entry."],["05","Order record","Compare product subtotal, delivery fee, total and separate statuses."]];
 demos.forEach((d,i)=>{const y=214+i*78;text(s,d[0],70,y,54,24,11,C.violet,{bold:true});text(s,d[1],142,y-2,250,30,17,C.ink,{font:SERIF});text(s,d[2],398,y,750,36,13,C.body);rule(s,142,y+49,1000,C.line,1);});
 text(s,"For defence: use a local test account and do not initiate a live payment.",70,625,1100,22,11,C.violet,{bold:true});
}
// 14 — Challenges and next steps.
{
 const s=base(14,"What is complete — and what remains","13  ·  Challenges & next steps",true,"The project keeps finished capabilities separate from work that still needs verification.");
 const finished=["Enquiry saving and CRM visibility have been tested.","Brevo enquiry replies have been delivered to a customer.","Delivery fee and transfer confirmation passed database integration tests."];
 const next=["Run an end-to-end Paystack test transaction with test credentials.","Verify late-payment review decisions against the active database and browser workflow.","Enforce and test a complete allowed order-status transition map.","Finish InfinityFree deployment checks and submit the live URL."];
 label(s,"Verified or implemented",72,222,500,true);
 finished.forEach((v,i)=>{text(s,String(i+1).padStart(2,"0"),72,266+i*76,42,24,10,C.violet,{bold:true});text(s,v,124,262+i*76,440,56,13,C.cream);});
 label(s,"Still to verify or complete",672,222,520,true);
 next.forEach((v,i)=>{text(s,String(i+1).padStart(2,"0"),672,266+i*76,42,24,10,C.lilac,{bold:true});text(s,v,724,262+i*76,468,56,12,C.muted);});
 text(s,"Late-payment review actions are present in code; do not treat that as proof of active-database or browser sign-off.",72,582,1110,42,10,C.lilac,{italic:true});
}
// 15 — Closing.
{
 const s=deck.slides.add();s.background.fill=C.plum;
 image(s,"closing.jpg",0,0,498,H,"cover","Fragrance image asset used in the Fragrance Flair storefront");
 box(s,478,0,22,H,C.plum);
 text(s,"FRAGRANCE FLAIR",562,124,620,30,11,C.lilac,{bold:true});
 text(s,"A better way\nto care for every\ncustomer.",562,186,630,230,37,C.cream,{font:SERIF});
 rule(s,565,452,98,C.violet,3);
 text(s,"A storefront for discovery.\nA CRM for consistent follow-through.",565,486,585,72,17,C.muted);
 text(s,"Thank you",565,596,400,40,20,C.violet,{font:SERIF,italic:true});
 rule(s,64,666,1152,C.plum2,1);text(s,"FRAGRANCE FLAIR  ·  PROJECT PRESENTATION",64,675,700,20,8,C.muted,{bold:true});text(s,"15 / 15",1086,674,130,22,9,C.muted,{align:"right"});
}

await fs.mkdir(build,{recursive:true});

const draft=path.join(build,"Fragrance_Flair_Project_Presentation.draft.pptx");
await(await PresentationFile.exportPptx(deck)).save(draft);
console.log(JSON.stringify({slides:deck.slides.items.length,draft,previewDir:build}));










