from pptx import Presentation
from pathlib import Path
from PIL import Image
import io
p=Presentation(r"C:\Users\HP\Desktop\fragrance flair\presentations\output\Fragrance_Flair_Project_Presentation.pptx")
for i,sh in enumerate(p.slides[0].shapes):
 print(i,sh.shape_type,sh.name,tuple(round(v/9525,1) for v in [sh.left,sh.top,sh.width,sh.height]), str(sh.fill.type) if hasattr(sh,"fill") else "-")
 if sh.shape_type==13:
  print("IMAGE",sh.image.content_type,len(sh.image.blob),sh.image.blob[:40])
  im.save(r"C:\Users\HP\Desktop\fragrance flair\presentations\.build\extracted-cover.jpg")

