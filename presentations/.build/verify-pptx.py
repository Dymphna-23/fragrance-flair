from pptx import Presentation
from pathlib import Path
import zipfile
p=Path(r"C:\Users\HP\Desktop\fragrance flair\presentations\output\Fragrance_Flair_Project_Presentation.pptx")
prs=Presentation(p)
with zipfile.ZipFile(p) as z:
    media=[(n,len(z.read(n))) for n in z.namelist() if n.startswith("ppt/media/")]
print("slides",len(prs.slides),"size_emu",prs.slide_width,prs.slide_height)
print("embedded_media",media)
assert len(prs.slides)==15
assert prs.slide_width==12192000 and prs.slide_height==6858000
assert len(media)==5 and all(size>10000 for _,size in media)
for i,slide in enumerate(prs.slides,1):
    texts=[sh.text.strip() for sh in slide.shapes if getattr(sh,"has_text_frame",False) and sh.text.strip()]
    imgs=sum(1 for sh in slide.shapes if sh.shape_type==13)
    assert texts, f"empty slide {i}"
    assert imgs==(1 if i in [1,4,15] else 2 if i==6 else 0), f"unexpected image count on slide {i}: {imgs}"
    for sh in slide.shapes:
        assert sh.left>=0 and sh.top>=0 and sh.left+sh.width<=prs.slide_width+20000 and sh.top+sh.height<=prs.slide_height+20000, f"out of bounds slide {i} {sh.name}"
    print(f"{i:02} text elements={len(texts):02}, images={imgs}, heading={texts[0].splitlines()[0]}")
