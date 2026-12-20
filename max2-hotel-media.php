<?php
declare(strict_types=1);

/**
 * Public hotel media for the reviewed supplement only. The index contains no start
 * payload, no MAX message ID and no conversation data. Each lookup must still match
 * the canonical public binding AND the active publication on this request.
 */
final class Max2HotelMedia
{
    private const CDN = 'https://raw.githubusercontent.com/pyatkoff/max-search-bot/';
    private const BOT = 'https://max.ru/id9704048781_1_bot';
    // TVID -> publication, title, country, immutable image path, SHA256 of
    // publication identity + original message/button hashes (FASTFILL), one row per hotel.
    private const INDEX = [
        143 => ['2421', 'SENTIDO CARIBBEAN SOMA BAY (EX. CARIBBEAN WORL', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/143.png', '8fd5823884eb54940dadac8bbe6c6b183bc164bc604f9b622cd7dac99cc90682'],
        164 => ['2451', 'CORAL SEA IMPERIAL SENSATORI (EX. CORAL SEA SE', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/164.png', 'a33c61d32f2486f69a2b4d69aca2eabc4e772bd3b1a460c4057636384aec1455'],
        234 => ['2424', 'SHARM GRAND PLAZA RESORT', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/234.png', 'd4f43b555788b892b00939df729c03c43322c8868b3ee696f7737965c3a0fbad'],
        307 => ['2427', 'MAKADI PALACE', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/307.png', '01efca1599fe32512b9e8722cc5de0433e9c41e4287858ebedb6e1d4be5bee02'],
        330 => ['2277', 'Mövenpick Resort Taba', 'Таба', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/330.png', '87fda4a1af1b4586bfc5e4ba0232b21a35b0f61cbfdfc8c1f0767cbf52ee92eb'],
        356 => ['2501', 'PREMIER LE REVE HOTEL & SPA ADULTS ONLY 16+', 'Египет', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/356.png', 'be8c2051bb62f65b2d3bc7f49d5453955041622f4b931b5a498dcc304bb53e82'],
        357 => ['2439', 'KAISOL ROMANCE SAHL HASHEESH (EX. SUNRISE ROMA', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/357.png', '7e95cba04a1d6d88a96fc9e1f57d58e2383d3836e9de8762aa5aa6eaee796599'],
        359 => ['2447', 'PRIMA LIFE MAKADI', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/359.png', '4a8f9a84c407b8ff053d14ae962b4d7062aa88587117986c9458b3abab532285'],
        372 => ['2521', 'REEF OASIS BLUE BAY', 'Египет', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/372.png', 'ae1eee65e39235af08b30aab6106cfecb6d2b83fa34fef2a5a86daa08829adfa'],
        438 => ['2408', 'FANTAZIA RESORT MARSA ALAM', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/438.png', 'b89cdea3adf7f333a15f89ad1e4299fe227eda62fcfbcff481240d8d6ad8c352'],
        537 => ['2674', 'AMANPURI', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/537.png', '22614b616bae32ff349241889f34cabbc1ef3f0eb2c607d39b6859d61a8c1cb8'],
        557 => ['2679', 'NOVOTEL PHUKET KATA AVISTA RESORT & SPA', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/557.png', '16e974ee83d1a520026eda7d1558cd28213e64874ceae74c55866ed98a4ddb53'],
        581 => ['2913', 'BEST WESTERN PREMIER BANGTAO BEACH RESORT & SP', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/581.png', 'a15a9b4cc7d2e09b4d6af3def76b0278f21ca754506e1857b6f0af6a8075e55b'],
        650 => ['2911', 'HOLIDAY INN RESORT PHUKET', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/650.png', 'b14548945aa05c15096817b3989b792277e894a3f36418647e14b7797ee017df'],
        677 => ['2920', 'BEYOND RESORT KARON ADULTS ONLY 18+', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/677.png', 'f45bd3cc44cee62b814621296ef8876270947a5f9ee4ff092d5e8f3a8a15ab1d'],
        682 => ['2786', 'KATATHANI PHUKET BEACH RESORT', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/682.png', '04a856bc317d519a411530abfe8795cd322aa45073406030ecb1c4300b7a3f5a'],
        712 => ['2770', 'ROYAL MUANG SAMUI VILLAS & SUITES', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/712.png', 'cf8d753ea6bd9c70d79a747e6636e0967654399eb13dda0a0b4316795ec48664'],
        728 => ['2921', 'NOVOTEL PHUKET RESORT', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/728.png', '167e6639c535f1a63b6edf81ab430c32a906bc1cc4723b6e1dea3225260cb270'],
        772 => ['2690', 'SALA PHUKET MAI KHAO BEACH RESORT', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/772.png', '81a0d2b8e6141f0f1f912d23ab544490d945d0cb3ac027c6abaedf780584cd11'],
        773 => ['2675', 'SALA SAMUI CHOENGMON BEACH RESORT', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/773.png', 'd58fa65721087cccc17e868d15a2f42307d78349eea3aa632acc7022fd08123c'],
        843 => ['2677', 'TWINPALMS PHUKET', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/843.png', '7c70162baab679919d14529b68e8e3d422126632d43b11156be76675068b0bfb'],
        1000 => ['2502', 'ARYCANDA KIRMAN PREMIUM', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/1000.png', '98df5a33fb472668537592c3d03bb156d4591c00d7f898740d8e9acc60b7db38'],
        1064 => ['2526', 'KAYA SIDE', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/1064.png', '866aabb76c72da76836370fdd92c26095953c758dfc49a122a54b5f2d7fbd434'],
        1078 => ['2460', 'TUI MAGIC LIFE BELEK (EX. CLUB ASTERIA BELEK)', 'Турция', '726bad8d418fcf1e0dd6431aaf364866a4848cff/.github/traffic-publish/commercial-wave8-20261118/1078.png', 'c5bbf00c459c5a1fe71f0102a5e8470cad91baa50eec55f614c74423166dc2fd'],
        1083 => ['2481', 'CLUB FELICIA VILLAGE', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/1083.png', 'acac80f6ec8cf35394e6e02baf9db711a1aa0739f1a539898e1f7a9f12e16b1b'],
        1108 => ['2483', 'CLUB KASTALIA HOLIDAY VILLAGE', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/1108.png', '4a1fd272328ef557448794ae4cb525e1132925275d172aa36783c3c2eb0cca05'],
        1111 => ['2527', 'CLUB MARCO POLO', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/1111.png', 'e066bb44a09c118e2c39fab47ae4934bbbca2d35b4a48b654999c8ac65478155'],
        1253 => ['2420', 'KAYA BELEK (EX. RIU KAYA BELEK)', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/1253.png', '8042e3d0548f3fb0c36b06a9cc6ea277d50012c7ad23c8d7e6af5b7e0c0cff13'],
        1321 => ['2318', 'LIBERTY HOTELS LARA', 'Турция', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/1321.png', '5c798f819f42285847b753a0967f9d8b5f1dd8666a8916c5017b79589bf98a37'],
        1428 => ['2426', 'SWANDOR HOTELS & RESORTS KEMER', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/1428.png', '2cdc5ac138a83885d265bf6adf819e0694546680a6bbd7aba52b0a2f141fd802'],
        1489 => ['2518', 'TUI BLUE SIDE ADULTS ONLY 16+', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/1489.png', 'dd85ce8779d8ff870e3b391c81f6df3097fcf6515da64c4b0bf582f40357fa75'],
        1517 => ['2407', 'SUENO HOTELS GOLF BELEK', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/1517.png', 'adf471f89f3ca94b57c6ec3a72d34f9ddafcfa69d4acf16c719b909c7161bb0d'],
        1518 => ['2387', 'Sueno Hotels Beach Side', 'Сиде', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/1518.png', '6e8074901d160eb5ab7fca9e1fb2b258193345a100bb970653968c036ee99a2c'],
        1615 => ['2401', 'BODRUM HOLIDAY RESORT & SPA', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/1615.png', '8f874dc37c044ecdd739e64f9493b3b8864454fd3329b63005292a0c79bc6773'],
        1618 => ['2522', 'CLUB & HOTEL LETOONIA', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/1618.png', '9fbfd3004486371d2aceca0cac37373d5ec1d737da9b72a3125f3a0259f2ac4a'],
        1679 => ['2462', 'CLUB TUANA FETHIYE (EX. MAJESTY CLUB TUANA PAR', 'Турция', '726bad8d418fcf1e0dd6431aaf364866a4848cff/.github/traffic-publish/commercial-wave8-20261118/1679.png', '6c0523b802d6771e9a9a74d4ccb7a5278b42537634cc4319410829372437ac2f'],
        1683 => ['2423', 'TUI BLUE GRAND AZUR (EX. GRAND AZUR MARMARIS)', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/1683.png', 'c2d7f714f6608bd9b2d7c8e2fe7be4d4205f58dd0a5a834925dc4d94331f2827'],
        1703 => ['2259', 'Royal Asarlık Beach Hotel & Spa', 'Бодрум', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/1703.png', '9f224ce93bfb57695adad358c0f4892330ff8f8026d347551a885cb7a654f4d8'],
        2026 => ['2691', 'HILTON PATTAYA', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/2026.png', '41cff2d262ce91bf22f19ad61053ab0ebdc0f083e3a68600d1e9689847876281'],
        2061 => ['2692', 'SILAVADEE POOL SPA & RESORT', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/2061.png', '6f69edc0e36693df273472abb52c6f71b6b4bbb0ff3dec1bd1822042df056158'],
        2139 => ['2479', 'CLUB BELCEKIZ BEACH', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/2139.png', '8ac63da13ad960ba37ffdc6bed13842ad74746f94f01af1895104a5c0ab724d4'],
        2161 => ['2381', 'TUI Magic Life Bodrum', 'Бодрум', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/2161.png', 'be5c819f42732fa13703733371f11f0d2b33be2381634fd693de114a79ff2f30'],
        2357 => ['2336', 'NUSA DUA BEACH HOTEL & SPA', 'Индонезия', '7192edb919d18210cef523f17a45c40eddbb66b2/.github/traffic-publish/commercial-wave6-tail13-20261118/2357.png', '4f4bbdbce40c3895f388ac1043c30a72a194f9b94d45bb32546d7b0010f79531'],
        2424 => ['2631', 'BAROS MALDIVES', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2424.png', '7684364cfa72d4f38b9539dd1e71d9cc62f8eaadee11150ef53940fb1fba19b4'],
        2429 => ['2632', 'CINNAMON HAKURAA HURAA MALDIVES (EX. CHAAYA LA', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2429.png', '7a373c2b4b39318b7f39c6a017d2b92c8bfc9de0a54889031b2090dfe382b618'],
        2433 => ['2651', 'COCO BODU HITHI', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2433.png', '9604d0687baead8aa7c5fa1f5041fc14eac89692ecefaa553d675a8f2e9675cd'],
        2437 => ['2570', 'CONSTANCE HALAVELI RESORT', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2437.png', '10102f0e9161010f41b086d459b47c207bfc9f18a782988aaf21fdb05cc43387'],
        2462 => ['2571', 'LILY BEACH RESORT & SPA', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2462.png', '69afacca0bb9f1aa020e7f444b305bfb9883dd045070788c7038365946320f38'],
        2477 => ['2594', 'ROYAL ISLAND RESORT & SPA', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2477.png', '946b280bbb907b80518241ad7a3baaf82d1ec83dc17fb8d9c37ae8b61ae021a1'],
        2483 => ['2589', 'TAJ CORAL REEF RESORT & SPA', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2483.png', 'cbb114b85ad2c6fb1c12989322559590ff22d3be641ca0fb8ec92e24c631e94f'],
        2495 => ['2338', 'JA MANAFARU DELUXE', 'Мальдивы', '7192edb919d18210cef523f17a45c40eddbb66b2/.github/traffic-publish/commercial-wave6-tail13-20261118/2495.png', '51a9d30c80c8b259d029e7564b2e3f999b3bd39134315b3ab27fd7d47a2c5fb5'],
        2497 => ['2339', 'AL AIN ROTANA HOTEL', 'ОАЭ', '7192edb919d18210cef523f17a45c40eddbb66b2/.github/traffic-publish/commercial-wave6-tail13-20261118/2497.png', 'f13539efb6171d6354d666edae7b101c26c15c613f2163b10c682427f3c7c529'],
        2511 => ['2335', 'AL RAHA BEACH HOTEL', 'ОАЭ', '7192edb919d18210cef523f17a45c40eddbb66b2/.github/traffic-publish/commercial-wave6-tail13-20261118/2511.png', 'c03bbd642625e0ac394257248cbde9ae6ea8a7acdfbc43c8d75bbd9ec0e1eb6a'],
        2572 => ['2237', 'HILTON DUBAI JUMEIRAH BEACH', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/2572.png', '587c54d572403de797dc490b26daedde721c4738277b8b3dfa8953befebd60c6'],
        2583 => ['2552', 'INTERCONTINENTAL DUBAI FESTIVAL CITY', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/2583.png', 'ab8f5c68a2f1d6a3a2e17068e4bbace9b3d75a848036eb912da660ac4ae4a967'],
        2584 => ['2519', 'INTERCONTINENTAL ABU DHABI', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/2584.png', 'aaf4e0da368fbcc60327d93ec062976032ccff2090ef8b7f0e6414b4effd0e63'],
        2590 => ['2466', 'DUSIT AJMAN (EX. AJMAN HOTEL)', 'ОАЭ', '726bad8d418fcf1e0dd6431aaf364866a4848cff/.github/traffic-publish/commercial-wave8-20261118/2590.png', '4d4abcc43edc6259c76dd8728ca45b0ee0c84eeae0d0fbd210d1377c4b2268d6'],
        2593 => ['2238', 'KHALIDIYA PALACE RAYHAAN BY ROTANA', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/2593.png', '91ef0c6011fe146856e2b758abb8fece30aefa5a4f4dbc02776e73eed33979c4'],
        2600 => ['2340', 'LE MERIDIEN ABU DHABI HOTEL', 'ОАЭ', '7192edb919d18210cef523f17a45c40eddbb66b2/.github/traffic-publish/commercial-wave6-tail13-20261118/2600.png', 'd4cca65f5f9973911353b8876d050217fb04b7b4b5d2cc9745b1f8ea2fba39ac'],
        2601 => ['2239', 'LE MERIDIEN AL AQAH BEACH RESORT', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/2601.png', '96b6e37a3b31079f8e730168dde8389cc8675c38f64b03e72b86b723ff3c2950'],
        2635 => ['2298', 'PARK ROTANA', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/2635.png', 'd2c285b66acaeb448f1883c1e17dbdcce71ed489c8aa87dcd22b32c10e350983'],
        2643 => ['2486', 'RAFFLES DUBAI', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/2643.png', 'ffd884beb6759d5a88c7c6c9315f8af0810c4dff412decf56aaa090a6cb8ac4e'],
        2680 => ['2314', 'THE ADDRESS DOWNTOWN DUBAI', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/2680.png', '67507430149e61aa3d7228886ace79b6298f5a7faf8b20abd830b9a747b4f5cb'],
        2721 => ['2261', 'Paradisus Varadero Resort & Spa', 'Варадеро', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/2721.png', 'e7390dd949369db16ba1348b6cbd3941561154289db478240e44ed4b9f2492ca'],
        2803 => ['2634', 'CINNAMON GRAND', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2803.png', 'a2787ed96fcd5ea69814156959a05a49185d29856cfa2e6b2974e7a137a5f46c'],
        2820 => ['2716', 'HERITANCE AHUNGALLA', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/2820.png', '776ca3ca9dbf30c44cbbcc1cd267fc88ad61eb75c1cde1723678bb9f00c1be1a'],
        2822 => ['2749', 'HILTON COLOMBO', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/2822.png', '037bfaba73aea985b427afcf9e41062eba3cf99c7fe38302e46d7490e849ca68'],
        2826 => ['2635', 'JETWING LIGHTHOUSE HOTEL', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2826.png', 'a001f882ea092575086f06f5d6183531e93b9d01e4f156b76fff01fdef3d9d67'],
        2835 => ['2717', 'HERITANCE AYURVEDA MAHA GEDARA ADULTS ONLY 16+', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/2835.png', 'f79ae029525d05f97e996a3c4ff3a12f9f32c9a37acd08f1620b6980214daad2'],
        2921 => ['2569', 'CONSTANCE MOOFUSHI RESORT', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/2921.png', 'c236bd4cb9466e480d203bd8bca760cab4ac13040be0da20f4e5fa6bdf9e47d8'],
        2980 => ['2699', 'HILTON HUA HIN RESORT & SPA', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/2980.png', 'af1dbd68bb22192718dc9ab8cd878253b086fdbaf2c6ab3d857b5d4d4ba2d8b4'],
        2990 => ['2922', 'KC GRANDE RESORT & SPA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/2990.png', 'd5c88c32fbe1cc643c3ab05850bfd07f2d5891b1d7cb0f76e6bdf01d7d4fd39c'],
        3418 => ['2482', 'TUI BLUE SHERWOOD BELEK ADULTS ONLY', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/3418.png', '99fa6d9381151c54440ec18bf49cfd31df9e692c01ca20b3e68b1104e529be7c'],
        4040 => ['2794', 'DIAMOND BAY RESORT & SPA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/4040.png', 'd7692be5fcc0218b52703422b703f9cc95a405470256a153d529ddb47215d355'],
        4053 => ['2834', 'TTC HOTEL PREMIUM - MICHELIA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/4053.png', '485fa7e7ada3a78cb24043eb4a80a4e5cd71c297eaf8b7aa49bdc5b85653829d'],
        4081 => ['2771', 'SUNRISE NHA TRANG BEACH HOTEL & SPA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/4081.png', 'c7d11780e09e40b9574c12b8583d036ab5a580d6cd3caf22f97b1845b8d5de2d'],
        4088 => ['2912', 'VICTORIA BEACH RESORT & SPA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/4088.png', '0366d33690f281737e8a9f9e9e00312111b1aebc56797a24daebc2cd5abdec90'],
        4339 => ['2736', 'MILLENNIUM HILTON BANGKOK', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/4339.png', 'a52783b8577696f9b2559490a9c825c8495bc88d241d8edcc155c190d3437baa'],
        4355 => ['2695', 'PARESA RESORT PHUKET', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/4355.png', 'b3522a0d86a5ed74f41cc7b77ea6784895ab7b0f1545816c68a35fa6c8b29804'],
        4518 => ['2442', 'THE RADISSON BLU RESORT FUJAIRAH', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/4518.png', '4f5d9623d54397c40d8e97556220081d8fecc11e79a09a09b689b52430e83ef7'],
        4920 => ['2936', 'GOLDEN COAST RESORT & SPA', 'Вьетнам', 'bb3b8c0235ea92e7b656cc41818ef7cd2ef81965/.github/traffic-publish/commercial-wave13-20261118/4920.png', '558790b4aa7684a2025b173048e94253df11332f5fd54aa5a3152fc0d9d750dc'],
        4957 => ['2908', 'VICTORIA HOI AN BEACH RESORT & SPA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/4957.png', 'e91bb5b4f0a0217f821cf32c16a2885724e1e1cbe62d2c21b62d92bde4a1b50d'],
        5399 => ['2606', 'JETWING BEACH', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/5399.png', '078111070fb85aae93996ce2f647b80ca919ff3b739db5c25e1c175921321d78'],
        5545 => ['2294', 'ROYAL ALHAMBRA PALACE', 'Турция', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/5545.png', '4de0d382faeb52aee294e167faebdb192cbc33a26bb7fc04159c9b6653ab3718'],
        7455 => ['2810', 'GRAND MERCURE DANANG', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/7455.png', '8987e15273e5630c45fdc9fe975dc155fe697b4078de9fd02ec9367adc1cda5a'],
        7899 => ['2710', 'CENTARA GRAND BEACH RESORT & VILLAS KRABI', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/7899.png', '2690ab3daa8ffdded0ec933d49dcccdf8e9d78f76b975baab69d5018af525322'],
        8033 => ['2739', 'COMO METROPOLITAN BANGKOK', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/8033.png', '4f412b5c94192f52b9a4f602ebd9b6482ea790afb6f8fab2a7ac073567b29dfb'],
        8096 => ['2672', 'PIMALAI RESORT & SPA', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/8096.png', 'ffd2df478dbb270807a855d53bb6d539069c5101bcaf19a99e198616cd069007'],
        8114 => ['2907', 'RAMADA RESORT BY WYNDHAM KHAO LAK', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/8114.png', 'e512a8bd56655d62ab4129e386067fcfa84b81181b8aa7c49dfc759ed354589a'],
        8164 => ['2737', 'SIAM KEMPINSKI', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/8164.png', 'ef415dd98c526177d87a110aa2bfbfde71de525e546d6ed256371a6002ca3b6c'],
        8212 => ['2738', 'THE SUKHOTHAI BANGKOK', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/8212.png', '7118a178a74fd5bd994cb6d4ca978bd71756a7b5411cf4954f0af83b710d4f9c'],
        8923 => ['2299', 'LE MERIDIEN DUBAI HOTEL & CONFERENCE CENTRE', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/8923.png', '1d72a71ef5dfd70e91d244a31a42c768ce608d305b9f28463adfae213bc51091'],
        8988 => ['2406', 'THE ST. REGIS SAADIYAT ISLAND RESORT', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/8988.png', 'd0c0fb5564565b71db8894d5b20f7a0c335076dc9aa59bd21055f517ea20d307'],
        11742 => ['2653', 'CONSTANCE BELLE MARE PLAGE', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11742.png', '87e1d2bd3565c40fe98bd7a4828e12afc9ef6c8067b254b167ae12020398ca3f'],
        11743 => ['2588', 'CONSTANCE LE PRINCE MAURICE', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11743.png', '18be47ead6be5dd2a7bfa5209a28ad8fa8c4dfbc40891697b66e0ba402711c8f'],
        11744 => ['2590', 'DINAROBIN BEACHCOMBER GOLF RESORT & SPA', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11744.png', '4b3e926fe5abfe36699345f444a6d21be9bbc28bb06bacdb38d01dd28962c0cc'],
        11746 => ['2196', 'Four Seasons Resort Mauritius at Anahita', 'Маврикий', 'a8ad440c6910fa4af0ba5337d759dbe5620c1377/.github/traffic-publish/commercial-wave6-first10-20261117/11746.png', '0f0667ec6f097f2cb5df8baaceeb386077270555d8a65f46c071934205b4b352'],
        11749 => ['2572', 'HERITAGE LE TELFAIR GOLF & SPA RESORT', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11749.png', 'fe71969af99b1cd6321e7648ddcc460c4f98b18a9bc8a827761bff901cf2fbd0'],
        11770 => ['2652', 'LUX BELLE MARE', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11770.png', '1ffac20ef2c88a2e322de873baed4e665381839a9fcb2a6f16e120014a4dc316'],
        11772 => ['2671', 'LUX GRAND GAUBE', 'Маврикий', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/11772.png', '7e7f77bc802d0d3bf4410df1e1d36c0c35b628d444bd31e8a1953c22c572b992'],
        11773 => ['2646', 'LUX LE MORNE', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11773.png', '823cf725bf3b56f947af788894b9b646fcad5a0f413d2e3ba0bdf4a0e8031d1d'],
        11786 => ['2574', 'ROYAL PALM BEACHCOMBER LUXURY', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11786.png', 'f9dd64a9b0e9fb8172bf415ccea6e1bd3381f0b8e52838d4330b9fe17deb4626'],
        11788 => ['2591', 'SHANDRANI BEACHCOMBER RESORT & SPA', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11788.png', '9f38f8ca57d46d158ab6317c1b864978f013e550560795b90b5329e2c8a6dd40'],
        11792 => ['2300', 'SOFITEL SO MAURITIUS BEL OMBRE', 'Маврикий', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/11792.png', 'c28d4cc3694a4f2db396ad61b4026692f36351e84ddac61687078b98ab49ae67'],
        11794 => ['2592', 'SUGAR BEACH RESORT', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11794.png', 'efd1c7f29b89fc532a9f6a12aabec7da1da3aec1449a3e2925d45b0d95696146'],
        11802 => ['2575', 'TROU AUX BICHES BEACHCOMBER', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11802.png', '64a43c76f6fd4e473850736c6c90f46dd362e1b8f25056948d2f9a2302ddb29a'],
        11832 => ['2607', 'CONSTANCE EPHELIA RESORT', 'Сейшелы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11832.png', '1ef52d4df4075230bc548772fd02aa665930dbf31b8bbc278e23afc2f93b91e8'],
        11873 => ['2647', 'CONSTANCE LEMURIA', 'Сейшелы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/11873.png', '810aae211336325a0f20fa0f19c4392691435e31980a2d6feb1cb99ae7a5e2a0'],
        12140 => ['2719', 'JETWING BLUE', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/12140.png', 'b773a83202732115e70795b8882a6c5272f9a36622e6de134e18ac470ccec480'],
        13124 => ['2829', 'THE SANDS KHAO LAK BY KATATHANI', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/13124.png', 'ec8d9c89adfc80a5eb5d849da4f6fbc4cfe0248bed83b5504a19d174e790a065'],
        13875 => ['2402', 'SENTIDO AKASSIA BEACH (EX. LTI AKASSIA BEACH)', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/13875.png', '0598a84f70336542f4f4f9acbfa6ebb6dbffd4472bbfd35e7a77ad7344bebc2a'],
        13890 => ['2241', 'COURTYARD BY MARRIOTT BALI NUSA DUA RESORT', 'Индонезия', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/13890.png', 'c6eb6341495db6621b7e70221f96f843634d3a727662f8d04fdc5cb5b1dab57f'],
        14132 => ['2767', 'MIA RESORT NHA TRANG', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/14132.png', '632961406c4602c7d82e806f52aef6e57baa6e644af73430b932ad23edf5f9a0'],
        15799 => ['2609', 'PARADISE BEACH', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/15799.png', '628a7e761a74b1fa1be4444ceae9df779a2071a5ea6a67dd07134e50b458cf01'],
        16776 => ['2555', 'IC HOTELS AIRPORT', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/16776.png', '3c3704e5c4c5b88451b3d4d3e0916fba82042085dc058f8c197e7a6c6737ae17'],
        16943 => ['2404', 'MARMARIS BAY RESORT BY MP HOTELS ADULTS ONLY 1', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/16943.png', '100330b5ff26438d1c76ff7f2d6d2ac7c4277737754e955711c9c33fa286a726'],
        17489 => ['2461', 'TUI MAGIC LIFE MASMAVI (EX. ROBINSON CLUB MASM', 'Турция', '726bad8d418fcf1e0dd6431aaf364866a4848cff/.github/traffic-publish/commercial-wave8-20261118/17489.png', '0027d66660a9619138ae252a58d6e650979eda446734914d6e386e197f12bc4c'],
        17513 => ['2316', 'LIBERTY HOTELS LYKIA ADULTS ONLY 16+', 'Турция', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/17513.png', '9d15cebfdfa58d7b2796343dcb7c70a380effa475b1974475e0cd65069dc52a8'],
        22617 => ['2772', 'AMIANA RESORT AND VILLAS NHA TRANG', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/22617.png', '212c50d131c5c796ff2be67708c73a81a2e38dcd55462f56ac231fe567cea7de'],
        22663 => ['2773', 'MANDARAVA RESORT & SPA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/22663.png', 'ad0bdd01f3ace8a4d3ca86caa67189e725af561ec9d51b943f0d011ec74b005f'],
        22676 => ['2440', 'SOFITEL DUBAI THE PALM RESORT & SPA', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/22676.png', 'b35635acc433ae8d78c1f848018df0b37529eea7193d36d820cf7eedaf2f8eff'],
        23285 => ['2503', 'SOFITEL ABU DHABI CORNICHE', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/23285.png', '2ac7fe03e193cf164d5de45b3f928f6e0e25feaebd8ecc4a348ea6aea95dff99'],
        23287 => ['2504', 'ST. REGIS ABU DHABI', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/23287.png', '220e271280d002013fe4d14b4b6af3a0b1985f24668a49327034fa165561d7ea'],
        24940 => ['2499', 'CONRAD DUBAI', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/24940.png', 'c91a98a1c20474d2c40a75484bba3ad98f59fed962328964c430bf96ea9cec0b'],
        27478 => ['2409', 'AJMAN SARAY A LUXURY COLLECTION RESORT', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/27478.png', '31a23738b8d03e09ed4c99fc2a1c7e42aaf6726ce5abae5b7c2b521ddd9b3f3f'],
        28400 => ['2242', 'SOFITEL BALI NUSA DUA BEACH RESORT', 'Индонезия', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/28400.png', '357da50433426856adc3295b3ebb44344dfb72eed73541c1633ce3eefc18fd9c'],
        28470 => ['2446', 'TUI MAGIC LIFE JACARANDA', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/28470.png', 'cba5e55ad43486f91da145469b438e3e6505a318bf93d852b2e3198ebade17ba'],
        28505 => ['2505', 'LIMAK EURASIA LUXURY', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/28505.png', 'e9ca43d0a8399b20819e2fb8dd7ac3335670033849421ce51d5b232f27d77b28'],
        32333 => ['2546', 'SOFITEL DOWNTOWN DUBAI', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/32333.png', '4d68b973b729617d5a8e0a26974020136adbd32ee440efd980fd7b0d823b6945'],
        35174 => ['2566', 'VELAA PRIVATE ISLAND', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/35174.png', '156b6a809f635d9f967e334b3159f2c4af22612772009d87e727f07a0d80d854'],
        36449 => ['2815', 'TTC IMPERIAL HUE', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/36449.png', '13a336c81d6c17f5758f32d2e02ff696d8b021d9ae2414b23af093b0ce4bd6ca'],
        37209 => ['2367', 'ROYAL TAJ MAHAL HOTEL', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/37209.png', '42c9ae95e480b958b879dfa010b0db5a458b8f61f8bba57f7c8501c7e57d5bbe'],
        37225 => ['2853', 'MUONG THANH LUXURY NHA TRANG', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/37225.png', '094bb1db7743b015b9b96f94e8fcc7149ecbd71a4ac37ba4da5d791786abcb4a'],
        39260 => ['2538', 'XPERIENCE KIROSEIZ PREMIER', 'Египет', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/39260.png', '673ffc90db4fcb6531e9b55a1c5e250078acf25ce58da5b744b2c4bbb4e2190e'],
        40880 => ['2506', 'LIMAK THERMAL BOUTIQUE HOTEL YALOVA', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/40880.png', '4a3b43a0a0134d682d8587463058482ffea5f7c43233ed5002c46a1a58b11f4d'],
        40897 => ['2849', 'GRANDE CENTRE POINT RATCHADAMRI', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/40897.png', '19ded2b22826a930a62e84605b22deda31dd2ebb3df117f8aec2b373c278a357'],
        40913 => ['2909', 'ROYAL BEACH BOUTIQUE RESORT & SPA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/40913.png', 'cac0f3c9f3ccbd6622b247664184833e9b10bf3ea2c0e2f93cfcac3f240cf1d5'],
        42534 => ['2850', 'U PATTAYA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/42534.png', '8315e7f643cdb077cff7f16fdac2ef6752bfb68810574abbab4ff3c3682c849c'],
        43238 => ['2648', 'CAPE WELIGAMA', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/43238.png', '0064f5fc3d8dd88fb3bc0b4b9d477e040710a4c761eafa10c10cb9245413f1a5'],
        43649 => ['2463', 'NOVOTEL MARSA ALAM', 'Египет', '726bad8d418fcf1e0dd6431aaf364866a4848cff/.github/traffic-publish/commercial-wave8-20261118/43649.png', '27ada4ba4b38f3d71406475941870bd2ef7d2f49f7feec0fa3a4c1b75e46ddee'],
        43701 => ['2649', 'SENTIDO HERITANCE NEGOMBO', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/43701.png', '75032c1686791e537155a16204c302cac2fc52b45603f161531073a8cfacba29'],
        43743 => ['2281', 'The Villa Bentota', 'Бентота', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/43743.png', 'c87886236c1540071b56fb0b50b363b5ecb206f203a2606171a05fa202e04917'],
        44442 => ['2851', 'ROYAL HOI AN MGALLERY', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/44442.png', '78233c40ff5d8ef721e712c88db3779fadd4c3eb76222897365f0422a3e0339a'],
        44491 => ['2507', 'INTERCONTINENTAL DUBAI MARINA', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/44491.png', '62112a0241098de772908036822109b6a0b6f14fd67a5079eab7bf23c4fd71ab'],
        44669 => ['2523', 'ROYAL M HOTEL BY GEWAN FUJAIRAH', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/44669.png', '1043579ec115bb254d7525f1374e39749ce63614074bcdfc095a369db009eaad'],
        45544 => ['2650', 'CINNAMON LODGE HABARANA', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/45544.png', '98af88870df49200f6206d139b13adbaf85be698acc4c66cf68af66a31e28a67'],
        46068 => ['2608', 'FURAVERI ISLAND RESORT & SPA', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/46068.png', 'b93736cc61b237e6b1fa2248c1311b38b761c05c89e7742f3505883106042f9b'],
        46323 => ['2369', 'HABTOOR PALACE, LXR HOTELS & RESORTS (EX. THE', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/46323.png', '8f67784e3cbb75df4c6a6e9fa91c880124d38b8740c0a25034f9861747f2501c'],
        46727 => ['2422', 'NIKKI BEACH RESORT & SPA', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/46727.png', '71fe0064608dca0140d438e09344feabde7ca0ab8b1982a177de50ef80674522'],
        47023 => ['2450', 'SIDE ROYAL PALACE HOTEL & SPA', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/47023.png', '87fa75f000ed63f08967590670b528bca02cfcdf8f9f87d898fa1aa1a7c3a422'],
        47468 => ['2826', 'GRAND TOURANE', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/47468.png', 'f27ead5e599cdccaed3edaca1001c32d28bd2853ef2c63a9c23bfeef997f24b7'],
        48795 => ['2384', 'Side Star Beach', 'Сиде', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/48795.png', 'd90bc2483776d93589f683d4dd341dd99c840dfcbb08db01765c7a5dd829b819'],
        50533 => ['2866', 'GRANDE CENTRE POINT HOTEL PLOENCHIT', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/50533.png', 'b7ca8806b2f1890d645ac85c4d9f00f0329e550df1365610f86d9f1c3103c46f'],
        50546 => ['2870', 'GRANDE CENTRE POINT SUKHUMVIT TERMINAL 21', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/50546.png', 'e890aba2f39697c5806d44270100e5831a2c0a7f735c1fe43090d2b7a48a6fb0'],
        50645 => ['2774', 'NOVOTEL PHU QUOC RESORT', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/50645.png', '36ed7f50dba77d1d6520de7d120ac288e9f1046d17d3cc6b9009dfe2fc1c702c'],
        50834 => ['2343', 'HILTON DUBAI AL HABTOOR CITY', 'ОАЭ', '7192edb919d18210cef523f17a45c40eddbb66b2/.github/traffic-publish/commercial-wave6-tail13-20261118/50834.png', '3ee7ccb19ea8c2beb0a2bbfff4fa56ebf59708400efa60d232a3808b158b15a4'],
        51002 => ['2792', 'CREST RESORT & POOL VILLAS', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/51002.png', '4fad7c19ed098870b1ae69266cbb0d1bd98d8956ee7e663226dd2a1074fc0769'],
        51240 => ['2593', 'SHANGRI-LAS HAMBANTOTA RESORT & SPA', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/51240.png', '298ebd56d172220ccb18d3d6dfc318906a5b423eb8eba46c370680e0f318660d'],
        52409 => ['2234', 'COCOON MALDIVES', 'Мальдивы', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/52409.png', 'd8f7bc29e90bc2c27d6de446ecdc5ffb9b17cf751723066bd749dcb04d7f9daa'],
        54709 => ['2868', 'WYNDHAM GRAND PHUKET KALIM BAY', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/54709.png', 'ffcacc19d5933b0492a6759ff11211d446ff58152a06e64ebec02d221131f932'],
        54735 => ['2923', 'MERCURE DANANG FRENCH VILLAGE BANA HILLS', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/54735.png', 'e738eb61d4f0a7af698204e65996b62fc66fea47437ceeeff6360d3114219602'],
        56078 => ['2586', 'KUDAFUSHI RESORT & SPA', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/56078.png', 'f02331794484e5e0c64b50c87d716f40e57b71a4e38802621911342c23354b92'],
        57476 => ['2428', 'THE RETREAT PALM DUBAI MGALLERY BY SOFITEL', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/57476.png', '0fc43e63b2ff35b7072856f6b35659a1c95153be63ebc69c9e19d1284e3d9b12'],
        57802 => ['2595', 'WELIGAMA BAY MARRIOTT RESORT & SPA', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/57802.png', '1efece3127b83ea898015c54d8e9cb62019e559712908914fa4a3c5ec3915ca1'],
        58743 => ['2627', 'FUSHIFARU MALDIVES', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/58743.png', '78af44b687104bc95360706cd6155caf27cdec714c14c454cd5cb932e7655305'],
        58808 => ['2487', 'KAYAKAPI PREMIUM CAVES CAPPADOCIA', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/58808.png', '40f9d208ffe1550d3722f54dc7348d96b0067685c62ffd60ba861d1406e8d246'],
        59084 => ['2441', 'TUI MAGIC LIFE SARIGERME', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/59084.png', 'ddf5969f1421900ab38f5689f36af99d938786c6f319cb155a0f56eed3ce88d2'],
        59539 => ['2480', 'W DUBAI THE PALM', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/59539.png', '5e5085a623aac2d525f329e208ffd7150a013df19cd70247ed3af31f4916114d'],
        59548 => ['2301', 'AL BANDAR ARJAAN BY ROTANA', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/59548.png', 'bbe15ef4d343da07961cf7bf613534ba663095260fd5146b371bc73e6de587a6'],
        59604 => ['2678', 'SALA SAMUI CHAWENG BEACH RESORT', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/59604.png', 'dddd7430c419460c25dac37f41fcb15b6395f173923be31e7951e7849631029c'],
        59912 => ['2811', 'MUONG THANH LUXURY', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/59912.png', '8d6590aae0cae75d165ba5d7cc4307df9e6868b389bd291a97bc8ee6d5e64b98'],
        60163 => ['2835', 'HOLIDAY INN VANA NAVA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/60163.png', '1b8b91c7857072b533222dd035d5a6b1526f3dbd44c3881f48750fe25dfb8531'],
        60231 => ['2633', 'VAKKARU MALDIVES', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/60231.png', 'ad58bccd9705b0760040d78b8805bc4410adb7ca99c603024267d82e74f46785'],
        60233 => ['2628', 'NOKU MALDIVES', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/60233.png', '9d7aa6fa8a65deec4df67cee24b16142c9c4507798635190b944ae80523ccbdd'],
        61579 => ['2910', 'CAMIA RESORT & SPA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/61579.png', '3f1b2cd307ab8faea2edcce6776edd26445279d48bb7fffe68e2b5db521fd75f'],
        63688 => ['2812', 'WYNDHAM DANANG GOLDEN BAY', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/63688.png', 'd360780e2befa5d84fa0f9e5e82301bb35427af745a2a815053fb482f008336e'],
        63689 => ['2766', 'GRANDVRIO OCEAN RESORT', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/63689.png', '1cc821a3e9127c8b6e9311aa22bb7f5d9dae7210ff5716a4b9224e155fc897b0'],
        64061 => ['2567', 'EMERALD MALDIVES RESORT & SPA', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/64061.png', '5578d8b82539ec3fe7f72c8fa5854c8db2a7a3e7edc77557b913d7991380f20a'],
        64079 => ['2730', 'JETWING SURF', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/64079.png', '87bdf234537f0db658285fb25d99fd6e21a062328d79c278c724fda85986d4fb'],
        64110 => ['2296', 'C MAURITIUS', 'Маврикий', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/64110.png', '926a87d8ca361e3a66ec83208aa78508664e73daf44bc3d6791598951bd42445'],
        64124 => ['2612', 'HERITANCE AARAH', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/64124.png', '7e44dfcc074f38a019fc2b3a2ef5b98b194f2bb1fb64223d21cd1bb636803c88'],
        64360 => ['2587', 'PARADIS BEACHCOMBER GOLF RESORT & SPA', 'Маврикий', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/64360.png', '4759b98e140c95865b0e5da3d3108f60dc9c28c857251fdea004881dff48d4d4'],
        64396 => ['2846', 'THE NATURE PHUKET', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/64396.png', '51417c7add27a506e847fad696cdf1586fcb6d325d8543c8b8cf7e3cca882912'],
        64528 => ['2934', 'SOL AN BANG HOMESTAY BEACH RESORT', 'Вьетнам', 'bb3b8c0235ea92e7b656cc41818ef7cd2ef81965/.github/traffic-publish/commercial-wave13-20261118/64528.png', '3fe1121810d0b0032ea39adfd9ba653b14d26a1ce4f3f567e998cb17d3ec5e3c'],
        64624 => ['2750', 'SHANGRI-LA COLOMBO', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/64624.png', 'fd44224dca8a6403686757f3daab58852248d7ead85bebd46ad6e4662616e812'],
        64955 => ['2629', 'THE NAUTILUS MALDIVES', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/64955.png', '5ededc1a61367e1958c410af5ca0a9c9733857367f61189a9faa2b249f6b3d9e'],
        64998 => ['2366', 'BANYAN TREE DUBAI (EX. CAESARS PALACE DUBAI)', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/64998.png', '9068eb99d8fdfd93f884229248a153cb1441485486e3b65f64a736519576c6d9'],
        65154 => ['2831', 'GRANDE CENTRE POINT PATTAYA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/65154.png', '4c9d5c1456be899244a90ad490d4f6e289f273c6b78c58e8d31f2a5247d7228b'],
        65342 => ['2443', 'SIDE ROYAL STYLE HOTEL', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/65342.png', '6b470ed83a6cf1325720f792f31f039563dc17a2ab3ee2095baa7fb9b444a43e'],
        66299 => ['2315', 'ADDRESS SKY VIEW', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/66299.png', '63a8f2daa48c77ae21e487cf223f1357f137726e2877e671dfc86e3520d27d28'],
        66371 => ['2871', 'WYNDHAM LEGEND HALONG HOTEL', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/66371.png', '10609d136a3d722b35c2846d6b2e19ab2dcc5ef995e8a68ba79a315e4482f10d'],
        66611 => ['2872', 'DIAMOND WESTLAKE SUITES', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/66611.png', 'fcdb0955511f889353654a8baa573b67dbf0245f2a088026286a660307d264d7'],
        66648 => ['2795', 'SILK SENSE HOI AN RIVER RESORT', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/66648.png', '334214e74737e0fa9775aba1976294eb8dea479c950e6810c17d278f19b1bcd9'],
        67048 => ['2541', 'KAYA ISTANBUL FAIR & CONVENTION', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/67048.png', '9df003bdac348e94d47b2a67decdc5e8896d556bb168a815c6477d0f49bc3d30'],
        67099 => ['2540', 'CANVAS DUBAI MGALLERY BY SOFITEL', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/67099.png', '17ee7efc2b2d728d715c56bc4e174aa2b4825e06e4f8783b77fefefcf21b18be'],
        67299 => ['2670', 'CINNAMON VELIFUSHI', 'Мальдивы', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/67299.png', 'ee15af5fe353f9b637be63a9b099596038a86dbfe758eeccb5c9f75fbc952b88'],
        67901 => ['2827', 'MUONG THANH LUXURY KHANH HOA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/67901.png', '8e6f68b0ce1bb08e42153bde9479ef6996c1a14bad2c1d449fd7bae3f19a0d70'],
        67903 => ['2867', 'MUONG THANH LUXURY VIEN TRIEU', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/67903.png', 'de35288665b1ced2ded90d9c2c2cee1dd3b9a0e849722e7a4724c96d754bf551'],
        68970 => ['2787', 'WYNDHAM GRAND NAI HARN BEACH PHUKET', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/68970.png', 'a3e331d73f03b58c2b33f8edad819d8094b597ee625a62651d38ca0ee073d1d3'],
        71238 => ['2775', 'OCEANFRONT BEACH RESORT AND SPA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/71238.png', '519f3b289407aee994903b0317f466d3b1bab0811f0a86752315cc0bd8f1f5be'],
        73509 => ['2403', 'PALACE BEACH RESORT FUJAIRAH', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/73509.png', '9a672c414ad1016db6b34dd19948d50c242beda8163127874322ed55b2562caa'],
        73893 => ['2400', 'VIDA BEACH RESORT UMM AL QUWAIN', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/73893.png', '2a80fed2d6930f6f4e5bf013b9543fb7dbe2f08a518351b1c9d9700ef1313c61'],
        73896 => ['2467', 'SOFITEL DUBAI THE OBELISK', 'ОАЭ', '726bad8d418fcf1e0dd6431aaf364866a4848cff/.github/traffic-publish/commercial-wave8-20261118/73896.png', '0150194f20467754b4f627000cd529bf6e57886fdfd5081d559971cbef821bff'],
        73995 => ['2302', 'AL JADDAF ROTANA', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/73995.png', 'a6601eb63ec85171ffa7898010df9ed08467e3e3f2a70a90db1742f4ddb9f5d2'],
        74019 => ['2464', 'HILTON PYRAMIDS GOLF', 'Египет', '726bad8d418fcf1e0dd6431aaf364866a4848cff/.github/traffic-publish/commercial-wave8-20261118/74019.png', '551ac16e94cb466731e280664261b125d03295f0a3fb398366b02d9c67364341'],
        74447 => ['2832', 'WYNDHAM LA VITA PHUKET', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/74447.png', 'b2cbf58905a416d9fafa93d7205808230ae7cc0dc070c8a980002de5f810e860'],
        74644 => ['2317', 'AL BANDAR ROTANA', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/74644.png', '2eaaac5fcefd1f7357d23824b65e5a3f747a5d67991f4c46552a862763c19fcb'],
        75042 => ['2539', 'CALYPTUS KIRMAN PREMIUM', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/75042.png', 'f3d53ce6210ff9bc5a86b43807e646741330b09d877e7f9cd3bc6e8d672d2069'],
        75800 => ['2553', 'CAIRO MARRIOTT HOTEL & OMAR KHAYYAM CASINO', 'Египет', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/75800.png', 'eb631e935908862b70aaea0b42c229d0f412fa8704cc26d567e887286a9bdde9'],
        76109 => ['2444', 'LAZULI HOTEL MARSA ALAM', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/76109.png', '57a75ae1bb1fbc10e4dca68cdba83c1feba48addbaf8eeefbed79f491c5c40f8'],
        76112 => ['2500', 'MELAS HOTEL ISTANBUL', 'Турция', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/76112.png', '9a89ec8d10774ca6ad30b38483cce8021f5c1c4160a6ca3c789f00fec5e35abf'],
        76226 => ['2365', 'SATAYA (EX. SATAYA RESORT MARSA ALAM)', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/76226.png', 'd64f01afcc9e338eaa02c6cb127eca1e124b7fca2dbe433bb059bc7434db70f6'],
        76458 => ['2235', 'CORA CORA MALDIVES', 'Мальдивы', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/76458.png', 'c785669cd7892be72b0561a1985308dd07404d2a8f4a0684660bdf8d8a40a17b'],
        76940 => ['2425', 'INTERCONTINENTAL RAS AL KHAIMAH MINA AL ARAB R', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/76940.png', 'b51b409cb141583445539eaf8901f9545a4415e816e59a25217406745a115aad'],
        77595 => ['2322', 'SUNDIA EXCLUSIVE BY LIBERTY FETHIYE ADULTS ONL', 'Турция', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/77595.png', '3d13bee890e6a2afd0dabf65edf7587ff9023d24bca1a51938a42a10c140c778'],
        77810 => ['2283', 'Mövenpick Resort El Sokhna', 'Айн эль Сохна', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/77810.png', '4bdc1b8f97be2d6f54a0878e24140f111a06ff836ef13d9da304811e9a28876e'],
        78210 => ['2303', 'THE WB ABU DHABI CURIO COLLECTION BY HILTON', 'ОАЭ', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/78210.png', '7c5c811f52411be5a398b34bb0d15b30aefeb395ea849ced193378b3af168205'],
        78317 => ['2788', 'OCEAN BAY RESORT & SPA PHU QUOC', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/78317.png', '8dc3139973c5f53caae99d1f6e44b2a2b67b7acf20b7c8e4a525e5fad4760e29'],
        78385 => ['2854', 'GRAND MERCURE KHAO LAK BANGSAK', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/78385.png', 'd22bcd55160352ca2b564f440a750bf99e8fd277f8e2dac75298da58991e3143'],
        78834 => ['2216', 'Club Med Seychelles', 'Сейшелы', '6b3b1b989f5db47c582b0198b993f33298c53cab/.github/traffic-publish/commercial-wave6-second10-20261117/78834.png', 'd26f81beca34492c92bfc721cf438c4ddbcccf53548e213d52a75847de353310'],
        78929 => ['2520', 'W DUBAI MINA SEYAHI', 'ОАЭ', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/78929.png', 'a52a12bad077c00438a406e97e3633882632df0074f3b8c9bc3a1084641ecc9b'],
        78938 => ['2568', 'EMERALD FAARUFUSHI RESORT & SPA', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/78938.png', '116f87e2475519b5a6d5613993e3c543a07182637760420f876af81d1bbac14a'],
        78964 => ['2368', 'XANADU MAKADI BAY', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/78964.png', '579b79b058c5e00b336e45199331c96f82b1a7b806003f0a17abddbf5fb95fa1'],
        79690 => ['2614', 'ALILA KOTHAIFARU MALDIVES', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/79690.png', '034afe096d3a54e39b6d49074bfa56fc43373dbf2906141f276ced832abb193d'],
        79974 => ['2547', 'HYATT REGENCY CAIRO WEST', 'Египет', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/79974.png', 'fbba366a100c4501eb7a9a250b09b4b6b79231b4eb94e4e29fab7de8732253d6'],
        79992 => ['2828', 'WYNDHAM GRAND KN PARADISE CAM RANH', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/79992.png', 'f38bdfc50211a946a46edc341bac2d3329631b57b993f60f1345480a24beda77'],
        80048 => ['2847', 'ROSAMIA HOTEL', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/80048.png', 'e6f87476a978cb025d3cea7c3479fd6da2dbe1224ddc485f8db8df36ef8eb605'],
        80224 => ['2813', 'POTIQUE HOTEL', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/80224.png', '6a7fb59a5829d6f19bc42f67dc008fe571d0459272004dd20d826edafaa75e28'],
        80620 => ['2789', 'GRANDE CENTRE POINT SPACE PATTAYA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/80620.png', 'eff091c081084f8b1b625f0792125c06235a9cd7aeb7897590a64a4c6fb2580d'],
        80656 => ['2852', 'DOLCE BY WYNDHAM HANOI GOLDEN LAKE', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/80656.png', '775f1122618988236675a366fce68b99e65332c4a6057f8d472b6da5d48f5369'],
        80748 => ['2349', 'Mövenpick Hotel Cairo Media City', 'Каир', '7192edb919d18210cef523f17a45c40eddbb66b2/.github/traffic-publish/commercial-wave6-tail13-20261118/80748.png', '93fef1f007a20c37d395b9109bf972fc7630d8efcb685b3bc7a1af20a7b54270'],
        80856 => ['2697', 'THE STANDARD HUA HIN', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/80856.png', '68c5159c019139428fd9782d261a4b68a39702c0b3b24b511b90812d9fc38276'],
        80866 => ['2895', 'LE SANDS OCEANFRONT DA NANG HOTEL', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/80866.png', '6ac149ce8dffaf2d5c7893e45edc710983e0ce5a71ef15b3912819ac51089f8d'],
        81420 => ['2806', 'SAILING CLUB SIGNATURE RESORT PHU QUOC', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/81420.png', 'abbffd21f6dadf6cae4209a5c086afc30359cdd7a5a26a882f089a0866279ce0'],
        81449 => ['2915', 'HOLIDAY INN RESORT SAMUI BOPHUT BEACH', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/81449.png', 'b6a9c43806d48d29a1a574b5d7c2c21f65a0c806d5cffc9ed59afe97bf3316f9'],
        81503 => ['2696', 'ANDAZ PATTAYA JOMTIEN BEACH', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/81503.png', '34f03c35047e514a5a3abf174f519bbe271dc5ff269026b301cb439e6c822133'],
        81577 => ['2768', 'WYNDHAM GARDEN CAM RANH RESORT', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/81577.png', '935a302983dc8e4463edf69fa9e514bb77251423b1097e3f1522e96942c96638'],
        82135 => ['2748', 'THE STANDARD BANGKOK MAHANAKHON', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/82135.png', '77a810ff3199aa8cf54892e533edd58358d0431e6a06c3ab2dd125793ef7b3d5'],
        82538 => ['2236', 'AVANI+ FARES MALDIVES RESORT', 'Мальдивы', 'ad1c3e08e53b0310239e7cd6a6e2cba93ac2f31c/.github/traffic-publish/commercial-wave6-next50-20261118/82538.png', '6d80facc3f79873f7b28cdb3ac7ede6dd88f7b6ec71d77329220f5d2a5c1e29c'],
        82676 => ['2610', 'DOUBLETREE BY HILTON WEERAWILA RAJAWARNA RESOR', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/82676.png', '9146271239810ece59caab4e77d607eaf045899d709fc839183b4ce60cc835eb'],
        100893 => ['2753', 'CHATRIUM GRAND BANGKOK', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/100893.png', '06b111515eef55433ef3527ad01fd1f2507b91f7b94e39916b2e2e8e7dd83e22'],
        103280 => ['2807', 'BEL MARINA HOIAN RESORT', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/103280.png', '7419a38af8caa664c998b1d141ecfeba17c894604318769c77d53386a7ee5a78'],
        103733 => ['2484', 'CLEOPATRA LUXURY RESORT NORTH COAST SIDI HENEI', 'Египет', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/103733.png', '124af554683070128263a7e80e99881bdc6a24df42690010fbc03dd5dc643dc0'],
        103745 => ['2873', 'GRAND MERCURE HANOI', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/103745.png', 'a2029ef456766f96bbbf1046c2293cc8ba3d91551150e482d217ec2ae8ee1590'],
        104048 => ['2544', 'HILTON ALEXANDRIA CORNICHE', 'Египет', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/104048.png', '75fefa6584d8ab772bc85336e5857104cfd4fb265d3144ba902f4fa475bd5cc5'],
        107941 => ['2855', 'WYNDHAM GARDEN NAITHON PHUKET', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/107941.png', '59c1fbb84290eb4118577812470de4b85a6cdbbee9ab08b7f323304708f2cd0c'],
        108317 => ['2194', 'Waldorf Astoria Seychelles Platte Island', 'Сейшелы', 'a8ad440c6910fa4af0ba5337d759dbe5620c1377/.github/traffic-publish/commercial-wave6-first10-20261117/108317.png', '7a1550b51249ed5e8f833de442f6dcfac2f32a0915e6292d8bc7f931ee82a6d9'],
        108372 => ['2808', 'WYNDHAM HUA HIN PRANBURI RESORT & VILLAS', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/108372.png', '37ba70f9864780076a6eb2feb60418c3138592c6d385e3979eb0952722aa373a'],
        109335 => ['2630', 'UGA CHENA HUTS', 'Шри-Ланка', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/109335.png', '7976f7f586f572ea96947f408da82dcf192edad3b038078b3eb23b85e2bd590c'],
        109889 => ['2732', 'UGA RIVA', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/109889.png', 'd62fb4b534ed9890ee73ae2c1832c3da75ff408eeb08f1e667f3998dbf65261d'],
        111404 => ['2769', 'TTC VAN PHONG BAY RESORT', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/111404.png', '99d6b52e55cbd0da797056d34a1fe031c5b9752a881eb864ad118f2eae5f50f7'],
        111406 => ['2790', 'GRAND OCEAN BAY RESORT & SPA PHU QUOC', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/111406.png', '144d2eca5aa5d86db35053402b6cef85f3a84e933965ab23eb6b15c06c1df1ca'],
        111488 => ['2874', 'SILK PATH GRAND HUE HOTEL', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/111488.png', 'a5cc378a5b57d530fe9939c59808d12a73e70f94f4712be8cad5d451d401e3a0'],
        112109 => ['2875', 'MIA SAIGON LUXURY BOUTIQUE HOTEL', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/112109.png', '48d949e501940209958cc4c6940bc033b4e25c35a80ecfe1ac43cb33d20fbfe3'],
        112266 => ['2809', 'WYNDHAM JOMTIEN PATTAYA', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/112266.png', '44510d3c01049dc647d6165e9338346125a78b67b797b1d4ddc00ebce0191a0e'],
        113052 => ['2869', 'THE LITTLE SHORE KHAO LAK BY KATATHANI', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/113052.png', '44712b0f253253f8804fff0b44a8502e81e578a4346daa01b5e8fb2916b6cfea'],
        113096 => ['2887', 'NOVOTEL HANOI THAI HA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/113096.png', 'd50d534b2784794a8b496ad00a7d11a6808603abefee4b686f315fecee9fd19e'],
        113387 => ['2888', 'GRANDE CENTRE POINT SURAWONG BANGKOK', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/113387.png', '2922c18690ff0a5ed6ed26f7fa91e5f6a18a52c059e70092cfd551809fd43dd9'],
        115905 => ['2889', 'ROYAL HALONG HOTEL', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/115905.png', 'f8a9867352f4a07bf54ee8cae2ccdaae0d10fd81072cb3f7728e6e83e5bb5c05'],
        116757 => ['2793', 'WYNDHAM HOI AN ROYAL BEACHFRONT RESORT & VILLA', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/116757.png', '2651725e7e81cd62133b7dab157b2b5151a874ca65557f7e9649fe07096b2b51'],
        118906 => ['2405', 'SENTIDO REEF OASIS SUAKIN RESORT & SPA', 'Египет', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/118906.png', 'b87fc5f193e291d9a9fa3431427465367d3b948fff4f22e87fa592a73d0ef84d'],
        118996 => ['2754', 'CINNAMON LIFE AT CITY OF DREAMS', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/118996.png', '28ec0eac7774f7aad83b974c4f6654887f1cbfa1ac258831b13ef929af4156ea'],
        121821 => ['2364', 'ROYAL ATLANTIS ICON', 'Турция', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/121821.png', '44db13ee750919c1e1caa98f9d34e7204cf5772fa17d6785c5a247052050aae1'],
        122841 => ['2545', 'SENTIDO NAGA BAY', 'Египет', '949e286dae2ffe31a5bf4113b38060d71506194c/.github/traffic-publish/commercial-wave9-20261118/122841.png', '086f8846de654f276c7c10611642a91f089dd35dc5b32f2908f2050dc868bf81'],
        126013 => ['2755', 'COURTYARD BY MARRIOTT COLOMBO', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/126013.png', 'd57619650e049ec12b4ae7af63f81c54ec95c98d9cd35828fe9d9cb1d2c8873e'],
        126132 => ['2615', 'CENTARA GRAND LAGOON MALDIVES', 'Мальдивы', 'e7892329c8e5fb11ccdc5d4fe65d6d73b24c6ced/.github/traffic-publish/commercial-wave10-20261118/126132.png', '4fe7a3258a3e2b7c6adefa608cd738ca903ecfd1c0219ecfa73df7875995613b'],
        127001 => ['2698', 'THE STANDARD PATTAYA NA JOMTIEN', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/127001.png', '736141a3cf137b8b3cd922ade0022d3c7ed2dc3c338fc29e0a48cd3fadbf4990'],
        128282 => ['2892', 'NAMIA RIVER RETREAT', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/128282.png', '92fd9da9e233e45c9a430ada429365dd264e89592e6917cbef3fe514389c56b9'],
        128495 => ['2791', 'AMIANA RESORT CAM RANH', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/128495.png', '97d85342b1dcb5f7bddad373ac399ce3b1bb8edaebb3cf25a935767a759d06ad'],
        129041 => ['2833', 'WYNDHAM SOLEIL DANANG HOTEL', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/129041.png', '9ce8b298dcf7896e8cf3306de5b360430077ef5ec5826c4b499c3f35608e5173'],
        129941 => ['2694', 'TWINPALMS TENTED CAMP PHUKET ADULTS ONLY', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/129941.png', '3d21f7614c0853609cccb402b7f9857f8e070a1872beb54607bfc6bdaa1571a9'],
        130774 => ['2814', 'MUONG THANH LUXURY SONG HAN', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/130774.png', '81a4d2925f55af00e853b1d97f394c79317f1d73ea1e8fed4b8489cafc8a015e'],
        131002 => ['2893', 'GRANDE CENTRE POINT LUMPHINI', 'Таиланд', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/131002.png', '5a422554612c27938d912d3a1d5721708a2066a79f8f64fdddaba8150db4ec53'],
        134103 => ['2733', 'UGA PRAVA', 'Шри-Ланка', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/134103.png', '556827070546c54cdbb16a64f2592e58e8f9f2fea36da204b712b36beaaebec8'],
        135441 => ['2337', 'BEACH ROTANA ALL SUITES', 'ОАЭ', '7192edb919d18210cef523f17a45c40eddbb66b2/.github/traffic-publish/commercial-wave6-tail13-20261118/135441.png', 'd23e3d5f04e4d0d43112a09953cd7053880a74d713cc06603870c8fee8388d02'],
        135442 => ['2445', 'SO/ RAS AL KHAIMAH', 'ОАЭ', '10cd3713e13a762c5585434072f9fb6fcd0e2eff/.github/traffic-publish/commercial-wave7-20261118/135442.png', '2701a8ab0fe0e3005d928719f982777c879357035638635d828af4aa7ca2d722'],
        150898 => ['2906', 'SWISS BELVILLAS SOLAVITA BINH TIEN', 'Вьетнам', 'bb8753438dcdad223339f58244038d33b265cb5a/.github/traffic-publish/commercial-wave12-20261118/150898.png', 'b7ca7d93f671a3f04852ddb34f907627c7b81c077f96f67ee71df99c94342636'],
        159358 => ['2713', 'TWINPALMS TREEHOUSES PHUKET', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/159358.png', '236645e20f8f0acff04dc245cbd173d6482772ffbcf6559da4d46ccfc8a1e804'],
        159960 => ['2714', 'CHATRIUM RAWAI RESORT', 'Таиланд', '075385b78090f58b9a4c4d7a5d867d8ddaaa31b8/.github/traffic-publish/commercial-wave11-20261118/159960.png', '67fce3f61a1c887cd40f30ee49c33a1a0856a6d6a0453d1735e63fff211263a0'],
    ];

    /** Parse two scalar keys once. PHP's built-in duplicate-key and array coercions do not apply. */
    public static function parameters(string $query): ?array
    {
        if (strlen($query) > 256 || substr_count($query, '&') !== 1) return null;
        $params = [];
        foreach (explode('&', $query) as $item) {
            $pair = explode('=', $item, 2);
            if (count($pair) !== 2 || !in_array($pair[0], ['offer', 'post'], true) || isset($params[$pair[0]])) return null;
            $params[$pair[0]] = rawurldecode($pair[1]);
        }
        if (!preg_match('~\Amax_[1-9][0-9]{0,8}\z~D', $params['offer']) ||
            !preg_match('~\Ahttps://max\.ru/channel_anytour/[a-zA-Z0-9_-]{11}\z~D', $params['post'])) return null;
        return $params;
    }

    /** The only SQL operation. Validate the current sent version and active manager source.
     * An intervening price edit must preserve the same publication, post URL, MID and exact CTA.
     * Project IDs in tracking maps are not APP database primary keys.
     */
    public static function activePublication(string $publication): ?array
    {
        require_once __DIR__.'/config.php';
        require_once __DIR__.'/services/ConversationDb.php';
        if (!ConversationDb::isConfigured()) throw new RuntimeException('UNAVAILABLE');
        $pdo = ConversationDb::connection();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $pdo->inTransaction()) {
            throw new RuntimeException('UNAVAILABLE');
        }
        $sql = <<<'SQL'
SELECT pp.id AS publication,
       SHA2(pp.external_message_id,256) AS message_sha,
       JSON_UNQUOTE(JSON_EXTRACT(v.snapshot_json,'$.post_url')) AS post,
       pp.start_payload AS route
FROM post_publications pp
JOIN post_channels pc ON pc.id=pp.post_channel_id AND pc.source_id=pp.source_id
JOIN projects p ON p.id=pc.project_id
JOIN conversation_sources s ON s.id=pp.source_id AND s.project_id=p.id
JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
WHERE pp.id=? AND BINARY p.project_key='anytour' AND p.is_active=1
  AND pc.is_enabled=1 AND s.is_active=1 AND BINARY s.handling_mode IN ('manager','ask')
  AND BINARY pc.platform='max' AND BINARY s.channel='max'
  AND BINARY pc.channel_id='-80492244209683'
  AND BINARY pc.bot_key='id9704048781_1_bot' AND BINARY pc.canonical_bot_username='id9704048781_1_bot'
  AND BINARY pc.bot_url='https://max.ru/id9704048781_1_bot'
  AND BINARY v.state='sent' AND v.claim_token IS NULL AND v.claimed_at IS NULL
  AND pp.external_message_id<>'' AND OCTET_LENGTH(v.snapshot_json)<=131072
LIMIT 2
SQL;
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$publication]);
        try {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) && $stmt->fetch(PDO::FETCH_ASSOC) === false ? $row : null;
        } finally {
            $stmt->closeCursor();
        }
    }

    /** Never consult APP for unlisted, cross-bound, or otherwise invalid requests. */
    public static function resolve(string $offer, string $post, callable $lookup): ?array
    {
        if (!preg_match('~\Amax_([1-9][0-9]{0,8})\z~D', $offer, $m)) return null;
        $tv = $m[1];
        if (!isset(self::INDEX[$tv])) return null;
        [$pub, $title, $place, $path, $seal] = self::INDEX[$tv];
        $pair = Max2CommonEntryEvidenceV2::publicBinding($pub);
        if (!is_array($pair) || ($pair['post_url'] ?? null) !== $post ||
            ($pair['post_id'] ?? null) !== $pub || ($pair['publication_id'] ?? null) !== $pub ||
            ($pair['hotel_id'] ?? null) !== $tv || ($pair['offer_id'] ?? null) !== $offer ||
            ($pair['alias'] ?? null) !== 'h1_'.substr(hash('sha256','anytour|'.$offer.'|'.$post),0,32)) return null;
        if (!preg_match('~\A[a-f0-9]{40}/\.github/traffic-publish/[A-Za-z0-9_-]+/'.$tv.'\.png\z~D', $path)) return null;
        $row = $lookup($pub);
        $token = $row['route'] ?? null;
        if (!is_string($token) || !preg_match('~\Ap_[A-Za-z0-9_-]{24}\z~D', $token) ||
            (string)($row['publication'] ?? '') !== $pub || ($row['post'] ?? null) !== $post ||
            !preg_match('~\A[a-f0-9]{64}\z~D', $row['message_sha'] ?? '')) return null;
        $photo = self::CDN.$path;
        $addressSha = hash('sha256',self::BOT.'?start='.$token);
        $identity = [$tv,$pub,$post,$title,$place,$photo,$row['message_sha'],$addressSha];
        if (!hash_equals($seal, hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)))) return null;
        return compact('offer','post','title','place','token','photo');
    }
}

if (PHP_SAPI === 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ob_start();
$code = 503;
$body = '{}';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        $code = 405;
    } elseif (!empty($_SERVER['PATH_INFO']) || !($q = Max2HotelMedia::parameters($_SERVER['QUERY_STRING'] ?? ''))) {
        $code = 400;
    } else {
        require_once __DIR__.'/services/Max2CommonEntryEvidenceV2.php';
        $card = Max2HotelMedia::resolve($q['offer'], $q['post'], [Max2HotelMedia::class, 'activePublication']);
        if ($card === null) {
            $code = 404;
        } else {
            $body = json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $code = 200;
        }
    }
} catch (Throwable $ignored) {
    $code = 503;
    $body = '{}';
}
ob_end_clean();
http_response_code($code);
header_remove('Access-Control-Allow-Origin');
header_remove('Access-Control-Allow-Credentials');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
if ($code === 405) header('Allow: GET');
echo $body;
