import path from "node:path";
import { pathToFileURL } from "node:url";
const SKILL_DIR = "C:/Users/HP/.codex/plugins/cache/openai-primary-runtime/presentations/26.1123.11515/skills/presentations";
const workspaceDir = "C:/Users/HP/Desktop/fragrance flair";
const candidatePath = path.join(workspaceDir,"presentations/.build/Fragrance_Flair_Project_Presentation.draft.pptx");
const finalPath = path.join(workspaceDir,"presentations/output/Fragrance_Flair_Project_Presentation.pptx");
const pythonExecutable = "C:/Program Files/WindowsApps/OpenAI.CodexPrimaryRuntime.v26-1123-915-0_26.1123.915.0_x64__3k8sg7r9htsxt/dependencies/python/python.exe";
const { finalizePresentation } = await import(pathToFileURL(path.join(SKILL_DIR,"container_tools/artifact_tool_utils.mjs")).href);
const result=await finalizePresentation({
  workspaceDir,candidatePath,finalPath,pythonExecutable,
  integrityValidatorPath:path.join(SKILL_DIR,"container_tools/inspect_presentation_package_integrity.py"),
  layoutValidatorPath:path.join(SKILL_DIR,"container_tools/inspect_presentation_layout_geometry.py"),
  layoutArgs:["--expected-slide-size-emu","12192000,6858000","--validate-bullet-geometry","--validate-heading-fit"],
  explicitTotalSlideCount:15,requiredNativeTableOwnerSlides:[],requiredNativeChartOwnerSlides:[],
  fontPolicy:{basis:"design",families:["Georgia","Arial"]},
  verifyArtifactToolImport:true,
  receiptPath:path.join(workspaceDir,"presentations/.build/Fragrance_Flair_Project_Presentation.validation.json")
});
console.log(JSON.stringify(result,null,2));
