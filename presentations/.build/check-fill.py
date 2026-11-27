from pptx import Presentation
p=Presentation(r"C:\Users\HP\Desktop\fragrance flair\presentations\output\Fragrance_Flair_Project_Presentation.pptx")
for sh in list(p.slides[0].shapes)[:10]:
    try:
        c=str(sh.fill.fore_color.rgb) if sh.fill.type else None
        typ=str(sh.fill.type)
    except Exception:c=None;typ="?"
    print(sh.name,sh.shape_type,typ,c,sh.text[:18] if sh.has_text_frame else "")
