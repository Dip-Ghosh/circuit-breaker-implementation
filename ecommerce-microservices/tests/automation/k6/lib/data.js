// Test fixtures shared by the suites.

const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

export function randomString(length) {
  let out = '';
  for (let i = 0; i < length; i += 1) {
    out += ALPHABET.charAt(Math.floor(Math.random() * ALPHABET.length));
  }
  return out;
}

export function pick(list) {
  return list[Math.floor(Math.random() * list.length)];
}

// Address-without-id (CONTRACTS §8.1/§8.3).
export function shippingAddress(name) {
  return {
    recipient_name: name || 'Nusrat Jahan',
    phone: '+8801712345678',
    line1: 'House 12, Road 5',
    line2: null,
    area: 'Dhanmondi',
    city: 'Dhaka',
    postal_code: '1205',
    country: 'BD',
  };
}

// What people actually type: typos, Bangla transliterations, brands and product types.
export const SEARCH_QUERIES = [
  // typos the search must forgive (fuzziness: AUTO)
  'minicket', 'miniket rice', 'basmoti', 'basmati rice', 'chinigura chal', 'smart tv 43', 'smrt tv', 'diper',
  'dipers newborn', 'sunflowr oil', 'soyabean oil', 'mustard oil', 'shampo', 'tooth paste', 'detergant',
  // Bangla transliterations
  'chal', 'dal', 'moshur dal', 'alu', 'dim', 'peyaj', 'roshun', 'ada', 'kacha morich', 'murgi', 'ilish mach',
  'rui mach', 'gorur mangsho', 'doi', 'chini', 'lobon', 'atta', 'moida', 'suji', 'cha pata', 'dudh', 'shorisha tel',
  // groceries and fresh produce
  'rice', 'lentils', 'potato', 'eggs', 'onion', 'garlic', 'ginger', 'green chilli', 'chicken', 'hilsa', 'beef',
  'yogurt', 'sugar', 'salt', 'flour', 'tea', 'milk powder', 'banana', 'mango', 'tomato',
  // electronics, baby care and personal care
  'walton fridge', 'led tv', 'rice cooker', 'blender', 'power bank', 'ceiling fan', 'baby wipes', 'baby lotion',
  'feeding bottle', 'toothpaste', 'face wash', 'hand wash', 'sanitary pads', 'soap',
  // brands
  'pran', 'aci', 'radhuni', 'teer', 'chashi', 'walton', 'samsung', 'huggies',
];

export const SUGGEST_PREFIXES = [
  'mi', 'min', 'bas', 'sma', 'dia', 'dip', 'cha', 'da', 'al', 'di', 'oi', 'ri', 'te', 'wal', 'sam', 'hug',
  'sha', 'too', 'egg', 'chi', 'pot', 'mur', 'dud', 'mor', 'ili', 'ba', 'so', 'fa', 'tv', 'rad',
];

export const SEARCH_SORTS = ['relevance', 'relevance', 'relevance', 'price_asc', 'price_desc', 'popular', 'newest'];

export const PRODUCT_QUERY = `query ProductPage($slug: String!) {
  product(slug: $slug) {
    id
    slug
    name
    brand
    category { slug name }
    priceFrom { amountMinor currency formatted }
    inStock
    defaultVariant {
      sku
      title
      price { amountMinor currency }
      effectivePrice { amountMinor currency }
      stockStatus
      stock { available inStock lowStock }
    }
    variants { sku title isActive stockStatus effectivePrice { amountMinor currency } }
    flashSale { id status remaining endsAt }
  }
}`;
