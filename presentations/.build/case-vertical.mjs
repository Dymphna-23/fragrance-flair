import {Presentation,PresentationFile} from "file:///C:/Program%20Files/WindowsApps/OpenAI.CodexPrimaryRuntime.v26-1123-915-0_26.1123.915.0_x64__3k8sg7r9htsxt/dependencies/node/node_modules/@oai/artifact-tool/dist/artifact_tool.mjs";
console.log("begin");
const p=Presentation.create({slideSize:{width:1280,height:720}});const s=p.slides.add();s.background.fill="#17101D";
const t=s.shapes.add({geometry:"textbox",position:{left:66,top:78,width:650,height:70},fill:"none",line:{style:"solid",fill:"none",width:0}});
console.log("shape");
t.text="FRAGRANCE";
console.log("assigned");
t.text.style={typeface:"Georgia",fontSize:"42pt",color:"#F6F1EA",verticalAlignment:"middle"};
console.log("styled");
await(await PresentationFile.exportPptx(p)).save("C:/Users/HP/Desktop/fragrance flair/presentations/.build/text-probe.pptx");
console.log("exported");


