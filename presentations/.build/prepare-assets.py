from PIL import Image
from pathlib import Path
root=Path(r"C:\Users\HP\Desktop\fragrance flair")
out=root/"presentations"/".build"
assets=[
 ("img/luxurious-perfume-bottle-adds-elegance-domestic-decor-generative-ai.jpg","hero.jpg",(1600,1200)),
 ("img/front-view-perfume-bottle-box-with-pink-rose-petals.jpg","closing.jpg",(1400,1800)),
 ("img/perfumes/tharwah-gold.jpg","tharwah.jpg",(700,900)),
 ("img/perfumes/philos-messenger.webp","philos.jpg",(700,900)),
 ("img/perfumes/khamrah.jpg","khamrah.jpg",(700,900)),
]
for src,name,size in assets:
    im=Image.open(root/src).convert("RGB")
    im.thumbnail(size,Image.Resampling.LANCZOS)
    im.save(out/name,"JPEG",quality=88,optimize=True)
    print(name,im.size,(out/name).stat().st_size)
