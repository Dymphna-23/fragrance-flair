import {Presentation,PresentationFile} from "file:///C:/Program%20Files/WindowsApps/OpenAI.CodexPrimaryRuntime.v26-1123-915-0_26.1123.915.0_x64__3k8sg7r9htsxt/dependencies/node/node_modules/@oai/artifact-tool/dist/artifact_tool.mjs";
console.log("begin");
const p=Presentation.create({slideSize:{width:1280,height:720}}); const s=p.slides.add(); s.background.fill="#17101D";
s.images.add({path:"C:/Users/HP/Desktop/fragrance flair/presentations/.build/hero.jpg",fit:"cover",position:{left:700,top:0,width:580,height:720},alt:"hero"});
console.log("image added");
await(await PresentationFile.exportPptx(p)).save("C:/Users/HP/Desktop/fragrance flair/presentations/.build/image-probe.pptx");
console.log("export saved");
