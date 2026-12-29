<?php

/*
|--------------------------------------------------------------------------
| Demo catalogue
|--------------------------------------------------------------------------
|
| Departments -> categories -> products -> variants. Prices are in BDT.
| Brand names are invented for the demo.
|
| Product: [name, brand, variants, options]
| Variant: [title, price, compare_at_price|null]
| Options: 'featured' => true, 'flash' => flash-sale price for the first variant,
|          'stock' => 0 to seed an out-of-stock product
|
*/

return [
    [
        'name' => 'Fruits & Vegetables', 'slug' => 'fruits-vegetables', 'icon' => 'leaf',
        'description' => 'Fresh produce, delivered the same day it is picked up from the market.',
        'children' => [
            ['name' => 'Fresh Fruits', 'slug' => 'fresh-fruits', 'products' => [
                ['Sagor Banana', 'Padma Fresh', [['12 pcs', 120, 140]], ['featured' => true]],
                ['Green Apple', 'Padma Fresh', [['500 g', 210, null], ['1 kg', 400, 440]]],
                ['Fuji Apple', 'Orchard Lane', [['1 kg', 380, 420]], ['flash' => 329]],
                ['Malta (Green Orange)', 'Padma Fresh', [['1 kg', 260, 290]]],
                ['Himsagar Mango', 'Rajshahi Orchards', [['1 kg', 180, 220], ['3 kg', 520, 640]], ['featured' => true]],
                ['Pomegranate', 'Orchard Lane', [['500 g', 330, null]]],
                ['Guava (Thai)', 'Padma Fresh', [['1 kg', 140, 160]]],
                ['Watermelon', 'Padma Fresh', [['each (approx. 3 kg)', 250, null]]],
                ['Dragon Fruit', 'Orchard Lane', [['500 g', 290, 320]], ['stock' => 0]],
            ]],
            ['name' => 'Fresh Vegetables', 'slug' => 'fresh-vegetables', 'products' => [
                ['Potato (Diamond)', 'Padma Fresh', [['1 kg', 55, 60], ['3 kg', 160, 180]], ['featured' => true]],
                ['Onion (Deshi)', 'Padma Fresh', [['1 kg', 110, 120]], ['flash' => 95]],
                ['Tomato', 'Padma Fresh', [['500 g', 60, null], ['1 kg', 115, null]]],
                ['Green Chilli', 'Padma Fresh', [['250 g', 40, 45]]],
                ['Garlic (Deshi)', 'Padma Fresh', [['250 g', 70, null], ['500 g', 135, 150]]],
                ['Ginger', 'Padma Fresh', [['250 g', 65, null]]],
                ['Cucumber', 'Padma Fresh', [['500 g', 45, null]]],
                ['Carrot', 'Padma Fresh', [['500 g', 50, 55]]],
                ['Cauliflower', 'Padma Fresh', [['each', 55, null]]],
                ['Spinach (Palong Shak)', 'Padma Fresh', [['1 bundle', 25, null]]],
            ]],
        ],
    ],
    [
        'name' => 'Meat & Fish', 'slug' => 'meat-fish', 'icon' => 'fish',
        'description' => 'Cleaned, cut and chilled, from trusted farms and ghats.',
        'children' => [
            ['name' => 'Chicken', 'slug' => 'chicken', 'products' => [
                ['Broiler Chicken (Skin Off)', 'Nova Farms', [['1 kg', 260, 280]], ['featured' => true]],
                ['Chicken Breast (Boneless)', 'Nova Farms', [['500 g', 230, null], ['1 kg', 450, 480]]],
                ['Chicken Drumsticks', 'Nova Farms', [['500 g', 190, null]]],
                ['Deshi Chicken (Whole)', 'Nova Farms', [['each (approx. 1 kg)', 620, 680]]],
            ]],
            ['name' => 'Beef & Mutton', 'slug' => 'beef-mutton', 'products' => [
                ['Beef (Bone In)', 'Nova Farms', [['1 kg', 780, 800]]],
                ['Beef Boneless', 'Nova Farms', [['500 g', 470, null], ['1 kg', 930, 980]], ['featured' => true]],
                ['Mutton (Khasi)', 'Nova Farms', [['1 kg', 1150, 1200]]],
            ]],
            ['name' => 'Fish', 'slug' => 'fish', 'products' => [
                ['Rui Fish (Cleaned)', 'Meghna Catch', [['1 kg', 380, 420]], ['featured' => true]],
                ['Hilsa (Ilish)', 'Meghna Catch', [['each (approx. 800 g)', 1350, 1500]], ['flash' => 1199]],
                ['Tilapia', 'Meghna Catch', [['1 kg', 240, null]]],
                ['Golda Chingri (Prawn)', 'Meghna Catch', [['500 g', 650, 700]]],
                ['Pangas Fillet', 'Meghna Catch', [['500 g', 210, null]]],
            ]],
        ],
    ],
    [
        'name' => 'Dairy & Eggs', 'slug' => 'dairy-eggs', 'icon' => 'milk',
        'description' => 'Milk, eggs, butter, cheese and yoghurt, kept cold all the way.',
        'children' => [
            ['name' => 'Milk', 'slug' => 'milk', 'products' => [
                ['Pasteurised Liquid Milk', 'Deshi Dairy', [['500 ml', 50, null], ['1 litre', 95, 100]], ['featured' => true]],
                ['Full Cream Milk Powder', 'Deshi Dairy', [['500 g', 420, 450], ['1 kg', 820, 880]]],
                ['UHT Chocolate Milk', 'Deshi Dairy', [['200 ml', 35, null]]],
            ]],
            ['name' => 'Eggs', 'slug' => 'eggs', 'products' => [
                ['Farm Eggs (Brown)', 'Nova Farms', [['12 pcs', 150, 165], ['30 pcs', 360, 400]], ['featured' => true, 'flash' => 139]],
                ['Duck Eggs', 'Nova Farms', [['6 pcs', 120, null]]],
            ]],
            ['name' => 'Butter & Cheese', 'slug' => 'butter-cheese', 'products' => [
                ['Salted Butter', 'Deshi Dairy', [['200 g', 290, 310]]],
                ['Mozzarella Cheese', 'Deshi Dairy', [['200 g', 360, null]]],
                ['Cheddar Cheese Slices', 'Deshi Dairy', [['10 slices', 280, 300]]],
            ]],
            ['name' => 'Yoghurt', 'slug' => 'yoghurt', 'products' => [
                ['Sweet Yoghurt (Mishti Doi)', 'Bogura Sweets', [['500 g', 180, null]], ['featured' => true]],
                ['Plain Yoghurt (Tok Doi)', 'Deshi Dairy', [['500 g', 120, null]]],
            ]],
        ],
    ],
    [
        'name' => 'Cooking Essentials', 'slug' => 'cooking-essentials', 'icon' => 'pot',
        'description' => 'Rice, lentils, oil, spices and everything else the kitchen runs on.',
        'children' => [
            ['name' => 'Rice', 'slug' => 'rice', 'products' => [
                ['Miniket Rice', 'Meghna Mills', [['5 kg', 390, 420], ['10 kg', 770, 820]], ['featured' => true]],
                ['Chinigura Aromatic Rice', 'Meghna Mills', [['1 kg', 160, 175], ['2 kg', 310, 340]], ['flash' => 139]],
                ['Najirshail Rice', 'Meghna Mills', [['5 kg', 420, null]]],
                ['Basmati Rice', 'Sundarban Foods', [['1 kg', 290, 320]]],
            ]],
            ['name' => 'Dal & Lentils', 'slug' => 'dal-lentils', 'products' => [
                ['Masoor Dal (Red Lentil)', 'Meghna Mills', [['1 kg', 135, 145]], ['featured' => true]],
                ['Moong Dal', 'Meghna Mills', [['500 g', 95, null]]],
                ['Chola Boot (Chickpeas)', 'Meghna Mills', [['1 kg', 120, 130]]],
            ]],
            ['name' => 'Oil', 'slug' => 'oil', 'products' => [
                ['Soybean Oil', 'Sundarban Foods', [['1 litre', 185, 195], ['5 litre', 900, 960]], ['featured' => true, 'flash' => 169]],
                ['Mustard Oil', 'Sundarban Foods', [['500 ml', 160, null], ['1 litre', 310, 330]]],
                ['Rice Bran Oil', 'Sundarban Foods', [['1 litre', 240, 260]]],
            ]],
            ['name' => 'Spices', 'slug' => 'spices', 'products' => [
                ['Turmeric Powder', 'Spice Route', [['100 g', 55, null], ['200 g', 105, 110]]],
                ['Chilli Powder', 'Spice Route', [['100 g', 60, null]]],
                ['Cumin Powder', 'Spice Route', [['100 g', 95, 100]]],
                ['Garam Masala', 'Spice Route', [['50 g', 75, null]]],
                ['Biryani Masala', 'Spice Route', [['50 g', 65, 70]], ['featured' => true]],
            ]],
            ['name' => 'Salt & Sugar', 'slug' => 'salt-sugar', 'products' => [
                ['Iodised Salt', 'Meghna Mills', [['1 kg', 42, null]]],
                ['White Sugar', 'Meghna Mills', [['1 kg', 135, 140]]],
                ['Brown Sugar', 'Meghna Mills', [['500 g', 110, null]]],
            ]],
            ['name' => 'Flour & Atta', 'slug' => 'flour-atta', 'products' => [
                ['Whole Wheat Atta', 'Meghna Mills', [['2 kg', 140, 150]]],
                ['Maida (Plain Flour)', 'Meghna Mills', [['1 kg', 70, null]]],
                ['Suji (Semolina)', 'Meghna Mills', [['500 g', 50, null]]],
            ]],
        ],
    ],
    [
        'name' => 'Snacks & Beverages', 'slug' => 'snacks-beverages', 'icon' => 'cup',
        'description' => 'Biscuits, crisps, noodles, tea, coffee and cold drinks.',
        'children' => [
            ['name' => 'Biscuits', 'slug' => 'biscuits', 'products' => [
                ['Butter Cookies', 'Crunchy Co.', [['300 g', 220, 240]], ['featured' => true]],
                ['Digestive Biscuits', 'Crunchy Co.', [['250 g', 140, null]]],
                ['Cream Sandwich Biscuits', 'Crunchy Co.', [['8-pack', 120, 130]]],
            ]],
            ['name' => 'Chips & Crisps', 'slug' => 'chips-crisps', 'products' => [
                ['Potato Crisps (Salted)', 'Crunchy Co.', [['50 g', 30, null], ['150 g', 85, 90]]],
                ['Spicy Chanachur', 'Bogura Sweets', [['300 g', 110, 120]], ['featured' => true]],
            ]],
            ['name' => 'Tea & Coffee', 'slug' => 'tea-coffee', 'products' => [
                ['Premium Black Tea', 'Sylhet Gardens', [['400 g', 260, 280]], ['featured' => true, 'flash' => 229]],
                ['Green Tea Bags', 'Sylhet Gardens', [['25 bags', 180, null]]],
                ['Instant Coffee', 'Bean Street', [['100 g', 450, 480]]],
            ]],
            ['name' => 'Juice & Soft Drinks', 'slug' => 'juice-soft-drinks', 'products' => [
                ['Mango Juice', 'Padma Fresh', [['1 litre', 140, 150]]],
                ['Lemon Soda', 'Fizz Lab', [['250 ml', 30, null], ['1.5 litre', 90, null]]],
                ['Mineral Water', 'Clear Spring', [['500 ml', 20, null], ['1.5 litre', 35, null]], ['featured' => true]],
            ]],
            ['name' => 'Noodles & Pasta', 'slug' => 'noodles-pasta', 'products' => [
                ['Instant Noodles (Masala)', 'Quick Bowl', [['8-pack', 160, 175]], ['featured' => true]],
                ['Macaroni', 'Quick Bowl', [['500 g', 95, null]]],
            ]],
        ],
    ],
    [
        'name' => 'Bakery', 'slug' => 'bakery', 'icon' => 'bread',
        'description' => 'Bread, buns and cakes baked fresh every morning.',
        'children' => [
            ['name' => 'Bread & Buns', 'slug' => 'bread-buns', 'products' => [
                ['Sandwich Bread', 'Morning Oven', [['400 g', 80, null]], ['featured' => true]],
                ['Brown Bread', 'Morning Oven', [['400 g', 95, null]]],
                ['Burger Buns', 'Morning Oven', [['4 pcs', 70, null]]],
            ]],
            ['name' => 'Cakes', 'slug' => 'cakes', 'products' => [
                ['Chocolate Sponge Cake', 'Morning Oven', [['500 g', 450, 500]]],
                ['Plum Cake', 'Morning Oven', [['350 g', 320, null]]],
            ]],
        ],
    ],
    [
        'name' => 'Personal Care', 'slug' => 'personal-care', 'icon' => 'drop',
        'description' => 'Everyday care for hair, skin and teeth.',
        'children' => [
            ['name' => 'Hair Care', 'slug' => 'hair-care', 'products' => [
                ['Anti-Dandruff Shampoo', 'PureCare', [['180 ml', 290, 320], ['340 ml', 520, 560]], ['featured' => true]],
                ['Coconut Hair Oil', 'PureCare', [['200 ml', 160, null]]],
            ]],
            ['name' => 'Skin Care', 'slug' => 'skin-care', 'products' => [
                ['Aloe Vera Face Wash', 'PureCare', [['100 ml', 240, 260]]],
                ['Moisturising Lotion', 'PureCare', [['200 ml', 380, null]]],
                ['Sunscreen SPF 50', 'PureCare', [['50 ml', 650, 720]], ['flash' => 549]],
            ]],
            ['name' => 'Oral Care', 'slug' => 'oral-care', 'products' => [
                ['Herbal Toothpaste', 'PureCare', [['140 g', 130, 140]]],
                ['Soft Toothbrush', 'PureCare', [['2-pack', 120, null]]],
            ]],
            ['name' => 'Soap & Body Wash', 'slug' => 'soap-body-wash', 'products' => [
                ['Neem Bathing Soap', 'PureCare', [['100 g', 55, null], ['4-pack', 200, 220]]],
                ['Shower Gel (Citrus)', 'PureCare', [['250 ml', 320, 350]]],
                ['Hand Wash Refill', 'PureCare', [['500 ml', 170, null]], ['featured' => true]],
            ]],
        ],
    ],
    [
        'name' => 'Home & Cleaning', 'slug' => 'home-cleaning', 'icon' => 'sparkle',
        'description' => 'Laundry, dishwashing and cleaning supplies for the whole home.',
        'children' => [
            ['name' => 'Laundry', 'slug' => 'laundry', 'products' => [
                ['Washing Powder', 'BrightHome', [['1 kg', 210, 230], ['2 kg', 400, 440]], ['featured' => true]],
                ['Liquid Detergent', 'BrightHome', [['1 litre', 360, null]]],
            ]],
            ['name' => 'Dishwashing', 'slug' => 'dishwashing', 'products' => [
                ['Dishwashing Liquid (Lemon)', 'BrightHome', [['500 ml', 140, 150]], ['flash' => 119]],
                ['Dishwashing Bar', 'BrightHome', [['3-pack', 90, null]]],
            ]],
            ['name' => 'Floor & Surface', 'slug' => 'floor-surface', 'products' => [
                ['Floor Cleaner (Pine)', 'BrightHome', [['1 litre', 230, 250]]],
                ['Toilet Cleaner', 'BrightHome', [['500 ml', 150, null]]],
                ['Glass Cleaner', 'BrightHome', [['500 ml', 170, 180]]],
            ]],
        ],
    ],
    [
        'name' => 'Baby Care', 'slug' => 'baby-care', 'icon' => 'baby',
        'description' => 'Gentle essentials for babies and toddlers.',
        'children' => [
            ['name' => 'Diapers & Wipes', 'slug' => 'diapers-wipes', 'products' => [
                ['Baby Diapers (Medium)', 'Kinder Bloom', [['40 pcs', 1150, 1250], ['80 pcs', 2200, 2450]], ['featured' => true]],
                ['Baby Wipes (Unscented)', 'Kinder Bloom', [['72 pcs', 220, 240]]],
            ]],
            ['name' => 'Baby Food', 'slug' => 'baby-food', 'products' => [
                ['Rice Cereal (6 months+)', 'Kinder Bloom', [['300 g', 480, null]]],
                ['Fruit Puree Pouch', 'Kinder Bloom', [['4-pack', 360, 390]]],
            ]],
        ],
    ],
    [
        'name' => 'Electronics', 'slug' => 'electronics', 'icon' => 'plug',
        'description' => 'Chargers, audio and small appliances for the home.',
        'children' => [
            ['name' => 'Mobile Accessories', 'slug' => 'mobile-accessories', 'products' => [
                ['20W Fast Charger (USB-C)', 'VoltEdge', [['White', 890, 990], ['Black', 890, 990]], ['featured' => true]],
                ['USB-C Cable (1 m)', 'VoltEdge', [['1 m', 290, 350], ['2 m', 390, 450]]],
                ['Power Bank 10000 mAh', 'VoltEdge', [['Black', 1650, 1900]], ['flash' => 1449]],
            ]],
            ['name' => 'Audio', 'slug' => 'audio', 'products' => [
                ['Wireless Earbuds', 'SoundBay', [['Black', 2490, 2990], ['White', 2490, 2990]], ['featured' => true]],
                ['Bluetooth Speaker (Mini)', 'SoundBay', [['Blue', 1850, 2100]]],
            ]],
            ['name' => 'Home Appliances', 'slug' => 'home-appliances', 'products' => [
                ['Electric Kettle (1.7 litre)', 'BrightHome', [['Steel', 1950, 2300]], ['featured' => true]],
                ['Rice Cooker (1.8 litre)', 'BrightHome', [['White', 3200, 3600]]],
                ['Steam Iron', 'BrightHome', [['Blue', 2100, null]]],
                ['LED Bulb 12W', 'VoltEdge', [['Cool white', 180, 200], ['4-pack', 650, 720]]],
            ]],
        ],
    ],
];
