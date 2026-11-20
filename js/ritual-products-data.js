// Product information and availability for bakhoor, oils and accessories.
window.ritualProducts = [
  {
    "name": "Sandal Oud",
    "category": "bakhoor",
    "size": "50 ml",
    "price": 3000,
    "image": "img/sandal oud.jpg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Halut 2",
    "category": "bakhoor",
    "size": "50 ml",
    "price": 3000,
    "image": "",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Juri",
    "category": "bakhoor",
    "size": "50 ml",
    "price": 3000,
    "image": "img/jury.jpg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Bury",
    "category": "bakhoor",
    "size": "50 ml",
    "price": 3000,
    "image": "img/bury.jpg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Fitri",
    "category": "bakhoor",
    "size": "50 ml",
    "price": 3000,
    "image": "img/fitri.jpg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Red Tobacco",
    "category": "oil",
    "size": "10 ml",
    "price": 2500,
    "image": "img/red-tobacco.jpg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Maracuja Musk",
    "category": "oil",
    "size": "10 ml",
    "price": 2500,
    "image": "img/musk-maracuja.jpg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Clay burner",
    "category": "accessory",
    "size": "",
    "price": 4500,
    "image": "img/clay-burner.jpeg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Ceramic Burner",
    "category": "accessory",
    "size": "",
    "price": 5500,
    "image": "img/ceramic burner.jpeg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Charcoal",
    "category": "accessory",
    "size": "",
    "price": 1500,
    "image": "img/charcoal.jpg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  },
  {
    "name": "Gas lighter",
    "category": "accessory",
    "size": "",
    "price": 1000,
    "image": "img/gas-lighter.jpeg",
    "imageNote": "",
    "sourceImageUrl": "",
    "sourcePage": "",
    "availability": "available"
  }
];

// Replace the committed fallback catalog with live database products when served through PHP.
window.ffRitualCatalogReady = (async () => {
  try {
    const root = document.body.dataset.root || '';
    const response = await fetch(`${root}backend/api/products.php`, {cache: 'no-store'});
    if (!response.ok) return;
    const result = await response.json();
    if (result.ok && Array.isArray(result.products)) window.ritualProducts = result.products;
  } catch { /* Keep the committed catalog for static preview/offline viewing. */ }
})();

