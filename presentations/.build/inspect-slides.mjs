import fs from 'node:fs/promises';
import { pathToFileURL } from 'node:url';
const {FileBlob,PresentationFile}=await import(pathToFileURL('C:/Program Files/WindowsApps/OpenAI.CodexPrimaryRuntime.v26-1123-915-0_26.1123.915.0_x64__3k8sg7r9htsxt/dependencies/node/node_modules/@oai/artifact-tool/dist/artifact_tool.mjs').href);
const p=await PresentationFile.importPptx(await FileBlob.load('C:/Users/HP/Documents/Dhozie_Gadget_CRM_Presentation.pptx'));
console.log('size',JSON.stringify(p.slideSize),'count',p.slides.items.length);
const s=await p.inspect({kind:'slide',maxChars:60000}); await fs.writeFile('C:/Users/HP/Desktop/fragrance flair/presentations/.build/reference-slides.ndjson',s.ndjson); console.log('inspect chars',s.ndjson.length);
for(let i=0;i<p.slides.items.length;i++){
 console.log('rendering',i+1);
 const blob=await p.slides.items[i].export({format:'png',scale:1});
 await fs.writeFile(`C:/Users/HP/Desktop/fragrance flair/presentations/.build/ref-${String(i+1).padStart(2,'0')}.png`,new Uint8Array(await blob.arrayBuffer()));
 console.log('saved',i+1);
}