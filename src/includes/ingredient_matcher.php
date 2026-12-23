<?php
/**
 * Links a recipe's ingredient ("50 g plain flour", "Mature cheddar", "Smör") to a row in the
 * ingredients table, so its nutrition can be counted.
 *
 * Why not just a fuzzy text match: the table mixes two very different kinds of rows.
 *   USDA (source 'usda')  basic foods with careful numbers: "Wheat flour, white, all-purpose, enriched, bleached"
 *   Open Food Facts ('off') shop products, often with only kJ or missing values: "Plain Flour", "Butter Biscuits"
 * A plain fuzzy match lands on products ("Butter" -> some brand without kcal) or on the wrong food
 * ("Coconut milk" -> "Oil, coconut"). So:
 *
 *   1. Clean the name: drop amounts, prep words ("coarsely grated"), sizes, packaging ("can", "shapes").
 *   2. Translate cooking words into the words USDA uses: "plain flour" -> flour wheat all-purpose,
 *      "double cream" -> cream heavy, "sweetcorn" -> corn sweet yellow canned, Swedish too ("smör" -> butter).
 *   3. Find USDA foods whose name has all of those words (full-text search), and take the plainest one:
 *      no "babyfood", "dry mix", "with added..." unless asked for, the food word first, the shortest name.
 *   4. Only if USDA has nothing: a shop product with exactly that name that has real numbers.
 *
 * Used by saveIngredientSections() (every save and import) and by
 * api/Food_data_Importer/script/fix_nutrition.php (re-links recipes saved before this existed).
 */

/**
 * Cooking words -> the words to look for in USDA names. Checked in order, first hit wins, so
 * specific phrases come before general ones ("ground coriander" before "coriander").
 * Keys are regexes run on the cleaned, lowercase name.
 */
const INGREDIENT_SYNONYMS = [
    // Names that contain another food's name: these go first ("apple cider vinegar" is not apples)
    '\b(apple )?cider vinegar|äppelcidervinäger'                               => 'vinegar cider',
    // Stock and broth before the meats ("chicken broth" is not chicken)
    '\bchicken (stock|broth|bouillon)|hönsbuljong|kycklingbuljong|kycklingfond|hönsfond' => 'soup stock chicken home-prepared|soup chicken broth ready-to-serve',
    '\bbeef (stock|broth|bouillon)|köttbuljong|oxbuljong|kalvfond|oxfond'     => 'soup stock beef home-prepared|soup beef broth ready-to-serve',
    '\b(vegetable )?(stock|broth|bouillon)|grönsaksbuljong|\bbuljong|\bfond\b' => 'soup vegetable broth ready serve',
    // Hot sauce before "sauce" words ("Louisiana hot sauce" found "Pulled pork in barbecue sauce")
    '\b(hot sauce|tabasco|sriracha|louisiana|chipotle sauce|chilisås|hot pepper sauce)' => 'sauce ready-to-serve pepper hot|sauce hot chile sriracha',
    // Dry mustard is a spice, not prepared mustard
    '\b(mustard (powder|seeds?)|dry mustard|ground mustard|senapspulver|senapsfrön)' => 'spices mustard seed ground',
    '\bcoconut milk|kokosmjölk'                                                => 'coconut milk canned',
    '\bpeanut butter|jordnötssmör'                                             => 'peanut butter smooth',

    // Flour, starch, baking
    '\bself[- ]?raising flour|self[- ]?rising flour|självjäsande'             => 'flour wheat self-rising',
    '\b(strong|bread) (white )?flour|vetemjöl special'                         => 'flour wheat bread',
    '\b(wholemeal|whole ?wheat|wholegrain|whole grain|graham) flour|grahamsmjöl|fullkornsvetemjöl' => 'flour wheat whole-grain',
    '\brye flour|rågmjöl'                                                      => 'rye flour',
    '\bcorn ?flour|cornstarch|corn starch|maizena|majsstärkelse|potatismjöl|potato starch' => 'cornstarch',
    '\b(almond flour|ground almonds|almond meal)|mandelmjöl'                  => 'nuts almonds',
    '\b(plain|all[- ]?purpose|white|wheat)? ?flour\b|vetemjöl|\bmjöl\b'      => 'flour wheat all-purpose',
    '\bbaking powder|bakpulver'                                                => 'leavening baking powder',
    '\bbicarbonate of soda|baking soda|bikarbonat'                             => 'leavening baking soda',
    '\b(dried |fast[- ]action |instant |active dry )?yeast|\bjäst'             => 'yeast baker',

    // Sugar and sweet
    '\b(icing|powdered|confectioners) sugar|florsocker'                        => 'sugars powdered',
    '\b(light |dark |soft )?brown sugar|muscovado|demerara|farinsocker|rörsocker' => 'sugars brown',
    '\b(caster|castor|granulated|white|golden caster)? ?sugar\b|\bsocker\b|strösocker' => 'sugars granulated',
    '\b(almond paste|marzipan)|mandelmassa|marsipan'                          => 'nuts almond paste',
    '\bvanilla sugar|vaniljsocker'                                             => 'sugars granulated',
    '\b(milk chocolate)|mjölkchoklad'                                          => 'candies milk chocolate',
    '\b(white chocolate)|vit choklad'                                          => 'candies white chocolate',
    '\bmaple syrup|lönnsirap'                                                  => 'syrups maple',
    '\bgolden syrup|ljus sirap'                                                => 'syrups table blends',
    '\bvanilla (extract|essence)|vaniljextrakt'                                => 'vanilla extract',
    '\b(dark |plain )chocolate|mörk choklad'                                   => 'chocolate dark 70-85',
    '\bcocoa( powder)?|kakao'                                                  => 'cocoa dry powder unsweetened',

    // Dairy and eggs
    '\b(double|heavy|whipping) cream|vispgrädde|\bgrädde\b'                    => 'cream heavy whipping',
    '\b(single|light|cooking) cream|matlagningsgrädde'                         => 'cream fluid light',
    '\bcr[eè]me fra[iî]che|sour(ed)? cream|gräddfil'                           => 'sour cream cultured',
    '\bcream cheese|färskost|philadelphia'                                     => 'cheese cream',
    '\b(greek|turkish|greek[- ]style) yogh?urt|turkisk yoghurt|grekisk yoghurt' => 'yogurt greek plain',
    '\b(natural |plain )?yogh?urt|\bfilmjölk|\byoghurt'                        => 'yogurt plain whole milk',
    '\bbuttermilk|kärnmjölk'                                                   => 'milk buttermilk fluid cultured',
    '\b(semi[- ]?skimmed|2%|reduced[- ]fat|low[- ]fat) milk|mellanmjölk'       => 'milk reduced fat 2',
    '\b(skimmed|skim|fat[- ]free) milk|lättmjölk|minimjölk'                    => 'milk nonfat fluid',
    '\bcoconut milk|kokosmjölk'                                                => 'coconut milk canned',
    '\bcondensed milk'                                                         => 'milk condensed sweetened',
    '\bevaporated milk'                                                        => 'milk evaporated',
    '\b(whole |full[- ]fat |fresh )?milk\b|\bmjölk\b|standardmjölk'           => 'milk whole 3.25 milkfat',
    '\bunsalted butter|osaltat smör'                                           => 'butter without salt',
    '\b(salted )?butter\b|\bsmör\b'                                            => 'butter',
    '\begg yolks?|äggul(a|or)'                                                    => 'egg yolk raw fresh',
    '\begg whites?|äggvit(a|or)'                                                  => 'egg white raw fresh',
    '\beggs?\b|\bägg\b'                                                        => 'egg whole raw fresh',
    '\bparmigiano( reggiano)?|parmesan|grana padano|parmesanost'               => 'cheese parmesan hard',
    '\bmozzarella'                                                             => 'cheese mozzarella whole milk',
    '\bfeta'                                                                   => 'cheese feta',
    '\bricotta'                                                                => 'cheese ricotta whole milk',
    '\bhalloumi'                                                               => 'cheese mozzarella whole milk',
    '\b(gruy[eè]re)'                                                           => 'cheese gruyere',
    '\b(emmental|swiss cheese)'                                                => 'cheese swiss',
    '\b(stilton|gorgonzola|blue cheese|ädelost)'                               => 'cheese blue',
    '\b(goat\'?s? cheese|chèvre|getost)'                                       => 'cheese goat soft',
    '\bcottage cheese|keso'                                                    => 'cheese cottage creamed',
    '\b(cheddar|red leicester|double gloucester|grated cheese|riven ost|\bost\b|hushållsost|prästost|västerbottensost|gouda|edam)' => 'cheese cheddar',

    // Oils and fats
    // "tomater i olja" is tomatoes, not oil: these come before the oils
    '\bsun[- ]?dried tomato(es)?|soltorkade tomater|semitorkade tomater'      => 'tomatoes sun-dried packed in oil drained',
    '\b(extra[- ]virgin )?olive oil|olivolja'                                  => 'oil olive salad cooking',
    '\b(sunflower) oil|solrosolja'                                             => 'oil sunflower',
    '\bcoconut oil|kokosolja'                                                  => 'oil coconut',
    '\bsesame oil|sesamolja'                                                   => 'oil sesame',
    '\b(vegetable|rapeseed|canola|neutral|cooking|frying) oil|rapsolja|matolja|\boil\b|\bolja\b' => 'oil canola',

    // Meat and fish
    '\b(pork )?(schnitzels?|cutlets?|chops?|loin)\b|fläskschnitzel|schnitzlar|schnitzel|kotlett|fläskfilé|pork tenderloin' => 'pork fresh loin center chops boneless raw',
    '\b(beef mince|minced beef|ground beef|lean mince|\bmince\b|nötfärs|köttfärs|blandfärs)' => 'beef ground 80 lean raw',
    '\b(pork mince|minced pork|ground pork|fläskfärs)'                         => 'pork fresh ground raw',
    '\b(turkey mince|minced turkey|ground turkey)'                             => 'turkey ground raw',
    '\bchicken (breasts?|fillets?|breast fillets?)|kycklingbröst|kycklingfilé' => 'chicken broilers fryers breast meat only raw',
    '\b(chicken )?drumsticks?|kycklingklubb|kycklingben'                       => 'chicken broilers fryers drumstick meat skin raw',
    '\b(chicken )?wings?|kycklingvingar'                                       => 'chicken broilers fryers wing meat skin raw',
    '\bchicken thighs?|kycklinglår'                                            => 'chicken broilers fryers thigh meat only raw',
    '\b(whole )?chicken\b|\bkyckling\b'                                        => 'chicken broilers fryers meat skin raw',
    '\b(streaky |smoked |back )?bacon|lardons|pancetta|\bbacon'                => 'pork cured bacon raw',
    '\bchorizo'                                                                => 'chorizo pork beef',
    '\b(sausages?|korv|chipolatas?)'                                           => 'sausage pork fresh raw',
    '\bham\b|\bskinka'                                                         => 'ham sliced regular',
    '\b(tuna steaks?|fresh tuna)'                                              => 'fish tuna fresh yellowfin raw',
    '\btuna\b.*\boil\b|\btonfisk i olja'                                       => 'fish tuna light canned oil drained',
    '\btuna\b|\btonfisk'                                                       => 'fish tuna light canned water drained',
    '\b(salmon|lax)'                                                           => 'fish salmon atlantic farmed raw',
    '\b(cod|torsk)'                                                            => 'fish cod atlantic raw',
    '\b(king )?prawns?|shrimps?|räkor'                                         => 'crustaceans shrimp raw',

    // Vegetables, fruit, herbs
    '\b(spring onions?|scallions?|green onions?|salladslök)'                   => 'onions spring scallions raw',
    '\b(rostade? lök|rostad lök|(crispy |french[- ]?)?fried onions?|crispy onions?|onion (crisps|crunch))' => 'onions crispy fried',
    '\b(red |white |brown |yellow )?onions?\b|rödlök|gul lök|\blök\b|schalottenlök|shallots?' => 'onions raw',
    '\bgarlic|vitlök'                                                          => 'garlic raw',
    '\bginger|ingefära'                                                        => 'ginger root raw',
    '\b(chopped|tinned|canned|crushed|plum|cherry tomatoes canned)? ?tomatoes\b.*\b(can|tin|chopped|crushed|tinned|canned)|\b(chopped|tinned|canned|crushed) tomatoes|krossade tomater|passata' => 'tomatoes red ripe canned packed tomato juice',
    '\btomato (pur[eé]e|paste)|tomatpuré'                                      => 'tomato products canned paste',
    '\b(cherry )?tomato(es)?\b|tomater?\b|körsbärstomater'                     => 'tomatoes red ripe raw year round average',
    '\b(sweet ?corn|corn kernels|majs)'                                        => 'corn sweet yellow canned whole kernel drained',
    '\b(courgettes?|zucchinis?|zucchini)'                                      => 'squash summer zucchini skin raw',
    '\b(aubergines?|eggplants?)'                                               => 'eggplant raw',
    '\b(red|yellow|orange) (bell )?peppers?|röd paprika|gul paprika'          => 'peppers sweet red raw',
    '\bgreen (bell )?peppers?|grön paprika'                                    => 'peppers sweet green raw',
    '\b(chil[il]i ?flakes|red pepper flakes|crushed red pepper|cayenne)|chiliflakes|chilliflakes|cayennepeppar|chilipulver' => 'spices pepper red cayenne',
    '\bthyme|timjan'                                                          => 'spices thyme dried',
    '\brosemary|rosmarin'                                                     => 'spices rosemary dried',
    '\b(dried )?oregano'                                                      => 'spices oregano dried',
    '\bblack pepper|svartpeppar|\bpepper\b|\bpeppar\b'                         => 'spices pepper black',
    '\bground coriander|coriander seeds?|korianderfrö|mald koriander'          => 'spices coriander seed',
    '\b(fresh )?(coriander|cilantro)|\bkoriander'                              => 'coriander cilantro leaves raw',
    '\b(fresh )?(flat[- ]leaf )?parsley|persilja'                              => 'parsley fresh',
    '\b(fresh )?basil|basilika'                                                => 'basil fresh',
    '\bspinach|spenat'                                                         => 'spinach raw',
    '\b(button |chestnut |white )?mushrooms?|champinjoner|svamp'               => 'mushrooms white raw',
    '\b(potato(es)?|potatis)'                                                  => 'potatoes flesh skin raw',
    '\bsweet potato(es)?|sötpotatis'                                           => 'sweet potato raw unprepared',
    '\b(carrots?|morötter|morot)'                                              => 'carrots raw',
    '\bcelery|selleri'                                                         => 'celery raw',
    '\bleeks?|purjolök'                                                        => 'leeks bulb lower leaf-portion raw',
    '\bbroccoli'                                                               => 'broccoli raw',
    '\bcauliflower|blomkål'                                                    => 'cauliflower raw',
    '\b(frozen )?peas\b|ärtor|gröna ärter'                                     => 'peas green frozen unprepared',
    '\bcucumbers?|gurka'                                                       => 'cucumber with peel raw',
    '\bavocados?'                                                              => 'avocados raw all commercial varieties',
    '\blemon juice|citronsaft|pressad citron'                                  => 'lemon juice raw',
    '\blime juice|limesaft'                                                    => 'lime juice raw',
    '\blemons?\b|citron'                                                       => 'lemons raw without peel',
    '\bbananas?|banan'                                                         => 'bananas raw',
    '\bapples?|äpple'                                                          => 'apples raw skin',

    // Pantry
    '\b(pasta|spaghetti|penne|fusilli|macaroni|tagliatelle|linguine|rigatoni|farfalle|conchiglie|orzo|lasagne sheets|lasagna|gnocchi|tortellini|ravioli|makaroner|spagetti)\b' => 'pasta dry enriched|pasta dry|macaroni dry|spaghetti dry',
    '\begg noodles|äggnudlar'                                                  => 'noodles egg dry enriched',
    '\b(rice noodles|risnudlar)'                                               => 'rice noodles dry',
    '\bnoodles|nudlar'                                                         => 'noodles egg dry enriched',
    '\b(brown rice|fullkornsris)'                                              => 'rice brown long-grain raw',
    '\b(basmati|jasmine|long[- ]grain|white|risotto|arborio)? ?rice\b|\bris\b|jasminris|basmatiris' => 'rice white long-grain regular raw enriched',
    '\b(porridge |rolled )?oats|havregryn'                                     => 'oats',
    '\bcouscous'                                                               => 'couscous dry',
    '\bquinoa'                                                                 => 'quinoa uncooked',
    '\b(red |green |puy )?lentils|linser'                                      => 'lentils raw',
    '\b(haricots? verts?|green beans|french beans|string beans)|gröna bönor|brytbönor|haricots? verts?' => 'beans snap green raw',
    '\b(wax beans|yellow beans)|vaxbönor'                                      => 'beans snap yellow raw',
    '\bcapers|kapris'                                                         => 'capers canned',
    '\b(dried|dry) (white|cannellini|haricot|navy) beans|torkade vita bönor'   => 'beans white mature seeds raw',
    '\b(white|cannellini|haricot|navy|butter) beans|vita bönor|cannellinibönor|smörbönor' => 'beans white mature seeds canned',
    '\b(burger|hamburger|brioche) buns?|hamburgerbröd'                        => 'rolls hamburger hotdog plain',
    '\b(iceberg|romaine|cos|little gem)( lettuce)?|isbergssallad|romansallad' => 'lettuce iceberg raw',
    '\blettuce|\bsallad\b|salladsblad'                                      => 'lettuce green leaf raw',
    '\bsesame seeds|sesamfrön'                                                => 'seeds sesame whole dried',
    '\bsmoked paprika|rökt paprikapulver|paprikapulver|\bpaprika powder'     => 'spices paprika',
    '\bcumin|spiskummin'                                                      => 'spices cumin seed',
    '\bchick ?peas|kikärtor'                                                   => 'chickpeas garbanzo mature seeds canned',
    '\b(kidney beans|kidneybönor)'                                             => 'beans kidney red mature seeds canned',
    '\b(black beans|svarta bönor)'                                             => 'beans black mature seeds canned',
    '\bsoy sauce|soja|sojasås'                                                         => 'soy sauce made soy wheat shoyu',
    '\bhoney|honung'                                                           => 'honey',
    '\bpeanut butter|jordnötssmör'                                             => 'peanut butter smooth',
    '\b(white wine )?vinegar|vinäger|ättik'                                   => 'vinegar distilled',
    '\bdijon mustard|english mustard|wholegrain mustard|\bmustard|senap'       => 'mustard prepared yellow',
    '\bmayonnaise|majonnäs'                                                    => 'salad dressing mayonnaise regular',
    '\bketchup'                                                                => 'catsup',
    '\b(sea )?salt\b|\bsalt\b|flingsalt'                                       => 'salt table',
    '\bwalnuts?|valnötter'                                                     => 'nuts walnuts english',
    '\balmonds?|mandlar'                                                       => 'nuts almonds',
    '\b(bread ?crumbs|breadcrumbs|panko|ströbröd)'                             => 'bread crumbs dry grated plain',
];

/**
 * Staple foods the app always knows, whatever food data was imported (source 'basic').
 * Values per 100 g from USDA SR Legacy. Named the way USDA names them, so the same search finds them.
 * The matcher prefers a real USDA row when there is one; these are the safety net for when the
 * import is missing a food or names it differently.
 *   [key, name, kcal, protein, carbs, fat, fiber, sugar, grams per ml, grams per piece]
 */
const INGREDIENT_BASICS = [
    ['pasta-dry',        'Pasta, dry, enriched',                                   371, 13.04, 74.67, 1.51, 3.2, 2.67, 0.38, null],
    ['pasta-wholewheat', 'Pasta, whole-wheat, dry',                                352, 13.87, 73.37, 2.93, 9.2, 2.74, 0.38, null],
    ['noodles-egg',      'Noodles, egg, dry, enriched',                            384, 14.16, 71.27, 4.44, 3.3, 1.88, 0.16, null],
    ['rice-white',       'Rice, white, long-grain, regular, raw, enriched',        365, 7.13, 79.95, 0.66, 1.3, 0.12, 0.77, null],
    ['rice-brown',       'Rice, brown, long-grain, raw',                           367, 7.54, 76.25, 3.2, 3.6, 0.66, 0.77, null],
    ['oats',             'Oats',                                                   389, 16.89, 66.27, 6.9, 10.6, 0.99, 0.41, null],
    ['flour-ap',         'Wheat flour, white, all-purpose, enriched, unbleached',  364, 10.33, 76.31, 0.98, 2.7, 0.27, 0.53, null],
    ['flour-sr',         'Wheat flour, white, all-purpose, self-rising, enriched', 354, 9.89, 74.22, 0.97, 2.7, 0.22, 0.53, null],
    ['sugar',            'Sugars, granulated',                                     387, 0, 99.98, 0, 0, 99.8, 0.85, null],
    ['sugar-brown',      'Sugars, brown',                                          380, 0.12, 98.09, 0, 0, 97.02, 0.83, null],
    ['sugar-powdered',   'Sugars, powdered',                                       389, 0, 99.77, 0, 0, 97.81, 0.5, null],
    ['honey',            'Honey',                                                  304, 0.3, 82.4, 0, 0.2, 82.12, 1.41, null],
    ['butter',           'Butter, salted',                                         717, 0.85, 0.06, 81.11, 0, 0.06, 0.96, null],
    ['milk',             'Milk, whole, 3.25% milkfat, with added vitamin D',       61, 3.15, 4.8, 3.25, 0, 5.05, 1.03, null],
    ['cream-heavy',      'Cream, fluid, heavy whipping',                           340, 2.84, 2.74, 36.08, 0, 2.92, 1.0, null],
    ['sour-cream',       'Cream, sour, cultured',                                  198, 2.44, 4.63, 19.35, 0, 3.41, 1.01, null],
    ['yogurt-greek',     'Yogurt, Greek, plain, whole milk',                       97, 9.0, 3.98, 5.0, 0, 4.0, 1.03, null],
    ['egg',              'Egg, whole, raw, fresh',                                 143, 12.56, 0.72, 9.51, 0, 0.37, null, 50],
    ['cheddar',          'Cheese, cheddar',                                        404, 22.87, 3.09, 33.31, 0, 0.48, 0.4, null],
    ['parmesan',         'Cheese, parmesan, hard',                                 392, 35.75, 3.22, 25.83, 0, 0.8, 0.4, null],
    ['mozzarella',       'Cheese, mozzarella, whole milk',                         300, 22.17, 2.19, 22.35, 0, 1.03, 0.47, null],
    ['oil-olive',        'Oil, olive, salad or cooking',                           884, 0, 0, 100, 0, 0, 0.91, null],
    ['oil-canola',       'Oil, canola',                                            884, 0, 0, 100, 0, 0, 0.92, null],
    // Rostad lök / crispy fried onions (typical shop product: about 600 kcal per 100 g)
    ['onion-crispy',     'Onions, crispy fried',                                   600, 6.0, 40.0, 44.0, 5.0, 8.0, 0.25, null],
    ['onion',            'Onions, raw',                                            40, 1.1, 9.34, 0.1, 1.7, 4.24, 0.67, 110],
    ['garlic',           'Garlic, raw',                                            149, 6.36, 33.06, 0.5, 2.1, 1.0, 0.57, 5],
    ['potato',           'Potatoes, flesh and skin, raw',                          77, 2.05, 17.49, 0.09, 2.1, 0.82, 0.63, 170],
    ['carrot',           'Carrots, raw',                                           41, 0.93, 9.58, 0.24, 2.8, 4.74, 0.53, 60],
    ['tomatoes-canned',  'Tomatoes, red, ripe, canned, packed in tomato juice',    16, 0.79, 3.47, 0.25, 1.9, 2.55, 1.03, null],
    ['pepper-red',       'Peppers, sweet, red, raw',                               31, 0.99, 6.03, 0.3, 2.1, 4.2, 0.62, 150],
    ['spinach',          'Spinach, raw',                                           23, 2.86, 3.63, 0.39, 2.2, 0.42, 0.13, null],
    ['mushrooms',        'Mushrooms, white, raw',                                  22, 3.09, 3.26, 0.34, 1.0, 1.98, 0.29, null],
    ['peas-frozen',      'Peas, green, frozen, unprepared',                        77, 5.22, 13.62, 0.4, 4.5, 5.0, 0.56, null],
    ['corn-canned',      'Corn, sweet, yellow, canned, whole kernel, drained solids', 67, 2.29, 14.34, 1.22, 2.0, 4.44, 0.68, null],
    ['chickpeas-canned', 'Chickpeas (garbanzo beans, bengal gram), mature seeds, canned, drained solids', 139, 7.05, 22.53, 2.77, 6.4, 4.01, null, null],
    ['lentils',          'Lentils, raw',                                           352, 24.63, 63.35, 1.06, 10.7, 2.03, 0.8, null],
    ['beef-ground',      'Beef, ground, 80% lean meat / 20% fat, raw',             254, 17.17, 0, 20.0, 0, 0, null, null],
    ['chicken-breast',   'Chicken, broilers or fryers, breast, meat only, raw',    120, 22.5, 0, 2.62, 0, 0, null, 170],
    ['bacon',            'Pork, cured, bacon, unprepared',                         417, 12.62, 1.28, 39.69, 0, 1.0, null, 28],
    ['salmon',           'Fish, salmon, Atlantic, farmed, raw',                    208, 20.42, 0, 13.42, 0, 0, null, null],
    ['tuna-canned',      'Fish, tuna, light, canned in water, drained solids',     86, 19.44, 0, 0.96, 0, 0, null, null],
];

/** Puts the staple foods above into the ingredients table (once; cheap to call again). */
function ensureBasicFoods(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = (int)$db->query("SELECT count(*) FROM ingredients WHERE source = 'basic'")->fetchColumn();
        if ($have >= count(INGREDIENT_BASICS)) return;

        $food = $db->prepare("
            INSERT INTO ingredients (source, source_id, name_en, energy_kcal, protein_g, carbs_g, fat_g, fiber_g, sugar_g, per_grams, category)
            VALUES ('basic', :key, :name, :kcal, :protein, :carbs, :fat, :fiber, :sugar, 100, 'Basics')
            ON CONFLICT (source, source_id) DO UPDATE SET
                name_en = EXCLUDED.name_en, energy_kcal = EXCLUDED.energy_kcal, protein_g = EXCLUDED.protein_g,
                carbs_g = EXCLUDED.carbs_g, fat_g = EXCLUDED.fat_g, fiber_g = EXCLUDED.fiber_g, sugar_g = EXCLUDED.sugar_g
            RETURNING id
        ");
        $density = $db->prepare("
            INSERT INTO ingredient_densities (id, grams_per_ml, grams_per_piece) VALUES (:id, :ml, :piece)
            ON CONFLICT (id) DO UPDATE SET grams_per_ml = EXCLUDED.grams_per_ml, grams_per_piece = EXCLUDED.grams_per_piece
        ");
        foreach (INGREDIENT_BASICS as [$key, $name, $kcal, $protein, $carbs, $fat, $fiber, $sugar, $ml, $piece]) {
            $food->execute([':key' => $key, ':name' => $name, ':kcal' => $kcal, ':protein' => $protein,
                ':carbs' => $carbs, ':fat' => $fat, ':fiber' => $fiber, ':sugar' => $sugar]);
            $id = (int)$food->fetchColumn();
            if ($ml !== null || $piece !== null) {
                $density->execute([':id' => $id, ':ml' => $ml, ':piece' => $piece]);
            }
        }
    } catch (PDOException $e) {
        error_log('ensureBasicFoods: ' . $e->getMessage());   // matching still works on the imported data
    }
}

/** Words that say how it was cut or prepared, not what it is. */
const INGREDIENT_NOISE = '/\b(fresh(ly)?|chopped|finely|roughly|coarsely|thinly|thickly|grated|sliced|diced|minced|crushed|'
    . 'peeled|deseeded|seeded|cored|trimmed|halved|quartered|cubed|torn|shredded|softened|melted|beaten|whisked|'
    . 'drained|rinsed|washed|cooked|uncooked|to taste|to serve|for frying|for greasing|optional|about|approx(imately)?|'
    . 'large|small|medium|big|heaped|level|rounded|generous|good[- ]quality|good|quality|ripe|organic|free[- ]range|'
    . 'british|english|swedish|italian|mature|mild|strong|vintage|extra|shapes|pieces|chunks|can|cans|tin|tins|tinned|'
    . 'jar|jars|pack|packs|packet|bag|handful|bunch|sprigs?|pinch|of|a|an|some|few|knob|dash|splash|'
    . 'hackad|hackade|finhackad|finhackade|riven|rivet|skivad|skivade|färsk|färska|stor|stora|liten|små|'
    . 'tärnad|tärnade|smält|rumsvarmt|kokt|kokta|burk|förp|påse|nypa|st)\b/u';

/** In a USDA name these mean "a different product" unless the cook asked for them. */
const INGREDIENT_AVOID = ['babyfood', 'baby', 'infant', 'toddler', 'human', 'fast', 'restaurant', 'imitation',
    'substitute', 'dehydrated', 'powder', 'dry', 'mix', 'prepared', 'school', 'formulated', 'frozen', 'boiled',
    'roasted', 'fried', 'baked', 'braised', 'broiled', 'grilled', 'stewed', 'cooked', 'canned', 'dried', 'reduced',
    'low', 'lowfat', 'nonfat', 'free', 'light', 'lite', 'sodium', 'without', 'added', 'sweetened', 'flavored',
    'chocolate', 'strawberry', 'condensed', 'evaporated', 'sauce', 'soup', 'pie', 'cake', 'cookies', 'snacks',
    'candies', 'beverages', 'alcoholic', 'industrial', 'commercial', 'mcdonald', 'kraft', 'heinz', 'kellogg',
    'usda', 'commodity', 'ns', 'nfs', 'whipped', 'spread', 'oil', 'juice', 'fortified', 'unenriched', 'bleached',
    'calcium', 'vitamin', 'blend', 'blends', 'skin', 'tops'];

/** "Coarsely grated mature cheddar" -> "cheddar"; "2 x 200g cans tuna" -> "tuna". */
function cleanIngredientName(string $name): string {
    $s = mb_strtolower($name, 'UTF-8');
    $s = preg_replace('/\(.*?\)/u', ' ', $s);                   // "(about 2 cups)"
    $s = preg_replace('/[,;].*$/u', '', $s);                     // ", coarsely grated"
    $s = preg_replace('/^[\d\s.,\/½¼¾⅓⅔x×-]+(g|kg|ml|l|oz|lb)?\b/u', ' ', $s); // amounts left in the name
    $s = preg_replace('/\d+([.,]\d+)?\s*(g|kg|ml|cl|dl|l|oz|lb)\b/u', ' ', $s);
    $s = preg_replace('/\s+(and|&|or|och|eller)\s+.*$/u', '', $s);   // "salt and pepper" -> "salt"
    $s = preg_replace('/\b(for|to)\s+(the\s+)?(serve|serving|garnish|decorate|dust|dusting|top|topping).*$/u', '', $s);
    $s = preg_replace('/[^\p{L}\p{N}\s%\'-]+/u', ' ', $s);
    $s = preg_replace(INGREDIENT_NOISE, ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/** The words to look for in USDA names, or the cleaned name itself when no synonym fits. */
/** Whole names that are too vague for a search ("cheese" found "Ham and cheese loaf"): what cooks usually mean. */
const GENERIC_FOODS = [
    'cheese'      => 'cheese cheddar',
    'hard cheese' => 'cheese cheddar',
    'onions'      => 'onions raw',
];

/**
 * A name that is exactly one of the food names, such as "Cheese, feta" picked from the suggestions
 * while typing: that food, as the cook chose it. Only USDA and the built-in basics (shop products
 * often share names and lack numbers).
 * @return array{id:int, name:string}|null
 */
function exactFoodMatch(PDO $db, string $name): ?array {
    $name = mb_strtolower(trim($name), 'UTF-8');
    if ($name === '' || !str_contains($name, ',')) return null;   // plain words go through the matcher
    ensureBasicFoods($db);
    $stmt = $db->prepare("
        SELECT id, name_en FROM ingredients
        WHERE lower(name_en) = :n AND source IN ('usda', 'basic') AND protein_g IS NOT NULL
        ORDER BY (source = 'usda') DESC, id LIMIT 1
    ");
    $stmt->execute([':n' => $name]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? ['id' => (int)$row['id'], 'name' => $row['name_en']] : null;
}

function ingredientSearchWords(string $cleaned, string $original): array {
    if (isset(GENERIC_FOODS[$cleaned])) {
        return ['words' => GENERIC_FOODS[$cleaned], 'synonym' => true];
    }
    // Synonyms see the name with its packaging words, so "tuna in spring water" and "chopped tomatoes" still read right
    $first = preg_replace(['/\(.*?\)/u', '/\s+(and|&|or|och|eller)\s+.*$/u'], ' ', mb_strtolower($original, 'UTF-8'));
    $context = $first . ' ' . $cleaned;
    foreach (INGREDIENT_SYNONYMS as $pattern => $words) {
        if (preg_match('/' . $pattern . '/u', $context)) {
            return ['words' => $words, 'synonym' => true];
        }
    }
    // Drop "in brine", "with herbs" etc. for the plain search
    $plain = trim(preg_replace('/\s+(in|with|i|med)\s+.*$/u', '', $cleaned));
    return ['words' => $plain, 'synonym' => false];
}

/** Best USDA (or built-in basic) row for these words, or null. */
function searchUsda(PDO $db, string $words): ?array {
    $words = trim($words);
    if ($words === '' || !preg_match('/\p{L}{2,}/u', $words)) return null;

    // Words the cook asked for are not a penalty ("dry" pasta, "canned" tuna)
    $asked = preg_split('/[\s-]+/u', $words);
    $avoid = array_values(array_diff(INGREDIENT_AVOID, $asked));
    $avoidRe = '\m(' . implode('|', array_map(fn($w) => preg_quote($w, '/'), $avoid)) . ')\M';
    $firstRe = '\m(' . implode('|', array_map(fn($w) => preg_quote($w, '/'), array_filter($asked, fn($w) => mb_strlen($w) > 2))) . ')';

    // The source list as a literal so Postgres can use the partial index fix_nutrition.php creates
    $stmt = $db->prepare("
        SELECT id, name_en
        FROM ingredients
        WHERE source IN ('usda', 'basic')
          AND to_tsvector('english', coalesce(name_en, '')) @@ plainto_tsquery('english', :words)
          AND (energy_kcal IS NOT NULL OR protein_g IS NOT NULL OR carbs_g IS NOT NULL OR fat_g IS NOT NULL)
        ORDER BY
            (name_en ~ '[A-Z]{4,}') ASC,      -- brand products in USDA ('SUPPER BAKES MEAL KITS...')
            (SELECT count(*) FROM regexp_matches(lower(name_en), :avoid, 'g')) ASC,
            (split_part(lower(name_en), ',', 1) ~ :first) DESC,
            (source = 'basic') ASC,
            (energy_kcal IS NULL) ASC,
            array_length(string_to_array(name_en, ','), 1) ASC,
            length(name_en) ASC
        LIMIT 1
    ");
    $stmt->execute([':words' => $words, ':avoid' => $avoidRe, ':first' => $firstRe ?: 'x^']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? ['id' => (int)$row['id'], 'name' => $row['name_en']] : null;
}

/**
 * The ingredients row for a recipe ingredient, or null when nothing fits well.
 * @return array{id:int, name:string}|null
 */
function match_ingredient(PDO $db, string $ingredient, ?string $english = null): ?array {
    // The English name (from the import's translation step, or ingredient_translator.php) is tried
    // first: the synonym list and USDA's names are English, so this works for recipes in any language.
    // But when our own word list knows the original name ("kycklingklubbor", "vita bönor"), that wins:
    // the list is checked by hand, the model's translation is a guess.
    $english = trim((string)$english);
    $knownWord = ingredientSearchWords(cleanIngredientName($ingredient), $ingredient)['synonym'];
    if (!$knownWord && $english !== '' && mb_strtolower($english, 'UTF-8') !== mb_strtolower(trim($ingredient), 'UTF-8')) {
        if ($hit = matchOneName($db, englishSearchName($english))) return $hit;
    }
    if ($hit = matchOneName($db, $ingredient)) return $hit;
    return ($knownWord && $english !== '') ? matchOneName($db, englishSearchName($english)) : null;
}

/**
 * "white beans, canned" -> "canned white beans": the translation puts the form after a comma, and the
 * cleaner drops everything after a comma (that's usually "finely chopped"). The form matters for nutrition.
 */
function englishSearchName(string $english): string {
    $english = mb_strtolower(trim($english), 'UTF-8');
    if (preg_match('/^([^,]+),\s*(.+)$/u', $english, $m)
        && preg_match_all('/\b(canned|dried|dry|smoked|frozen|cooked|fresh|ground|raw|roasted|low fat|light|whole grain|wholemeal)\b/u', $m[2], $forms)) {
        return implode(' ', $forms[1]) . ' ' . $m[1];
    }
    return $english;
}

function matchOneName(PDO $db, string $ingredient): ?array {
    $cleaned = cleanIngredientName($ingredient);
    if ($cleaned === '' && trim($ingredient) === '') return null;

    ensureBasicFoods($db);

    // 1. USDA (and the built-in basics), via the cooking-word synonyms; some list fallbacks after a |
    $search = ingredientSearchWords($cleaned, $ingredient);
    foreach (explode('|', $search['words']) as $words) {
        if ($hit = searchUsda($db, $words)) return $hit;
    }

    // 2. USDA, plain words; then just the last word ("smoked paprika" -> "paprika")
    if ($search['synonym'] && $cleaned !== '' && ($hit = searchUsda($db, $cleaned))) return $hit;
    $words = preg_split('/\s+/u', $cleaned);
    $last = end($words);
    // ...but not words that only say what kind of thing it is ("sweet chili sauce" -> "sauce" found pulled pork)
    $tooVague = ['sauce', 'sås', 'mix', 'powder', 'pulver', 'dressing', 'paste', 'seasoning', 'spread', 'crisps', 'chips'];
    if (count($words) > 1 && mb_strlen((string)$last) >= 4 && !in_array($last, $tooVague, true)
        && ($hit = searchUsda($db, $last))) return $hit;

    // 3. A shop product with exactly this name (Swedish and German names too), that has real numbers.
    //    Products often list only kJ, so energy may be missing; the macros are enough (see nutrition.php).
    $stmt = $db->prepare("
        SELECT id, name_en FROM ingredients
        WHERE (lower(name_en) = :n OR lower(name_sv) = :n OR lower(name_de) = :n)
          AND protein_g IS NOT NULL AND carbs_g IS NOT NULL AND fat_g IS NOT NULL
        ORDER BY (source = 'usda') DESC, (energy_kcal IS NULL) ASC, (fiber_g IS NULL) ASC, id
        LIMIT 1
    ");
    foreach (array_unique([mb_strtolower(trim($ingredient), 'UTF-8'), $cleaned]) as $name) {
        if ($name === '') continue;
        $stmt->execute([':n' => $name]);
        if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) return ['id' => (int)$row['id'], 'name' => $row['name_en']];
    }
    return null;
}
