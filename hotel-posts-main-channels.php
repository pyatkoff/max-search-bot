<?php
declare(strict_types=1);

// MAX2 receipts: #211/7027609527 (19), #1566/7031997542 (4), #1566/7049044623 (11).
// The URL pin preserves the original entry and all of its advertising parameters.
const ANYTOUR_MAIN_MAX_NEW_ROUTES = [
    'max_106' => ['f54fd0448a6c3197bbe372ee0c97a08de39b5309f79123179e4d9b533e300932', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGRhMWNlOGVhY2Y1NTI5MzNlODE0NjkwYjQxYzlhZGEiLCJvZmZlcl9pZCI6Im1heF8xMDYifQ'],
    'max_109' => ['894566573fca77e472604b853113a98040f384fdf13e5c7fb185f1ce1294ec24', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTJjMzliMWVmMzViOTM5N2ZlZDYxOWE0ZWU2NWM3ZTEiLCJvZmZlcl9pZCI6Im1heF8xMDkifQ'],
    'max_110' => ['71636d9b41a46f44739e829b031c85adc2e23cba301d916097f0e6972d2819a2', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTEyY2E1Y2YyZmEzODE4OWRmMjA0NDNjNjM1MTYyN2IiLCJvZmZlcl9pZCI6Im1heF8xMTAifQ'],
    'max_111' => ['7bcf7aa76933582b1ae77b36d7e445f23f77b94f9c7016a192ce2e72e7ee6bea', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZmFkNjY5YjdlZTBmNGFkNTc5YWNkZDE3ODViZGU3NDEiLCJvZmZlcl9pZCI6Im1heF8xMTEifQ'],
    'max_114' => ['d574766f09a149c51d9ccef7421297eccb13571ddd2a46fa6294f3cf941e62e3', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOGVjMjQ5YjdjNjMzMzU2MWM1NTYyYWI5MzZjNzFhMzkiLCJvZmZlcl9pZCI6Im1heF8xMTQifQ'],
    'max_125' => ['41744577263b84289e80bd0a182c6ac841a78365f100855044d81ec11779f687', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjk4N2U0ZTcyM2JjNjc3YTAyMWYxY2I2ZjcyNDk3MDAiLCJvZmZlcl9pZCI6Im1heF8xMjUifQ'],
    'max_133' => ['b64504c54538049e3abf898f7e7174fc5a8299e80d7ecc09efa3684a0faf4903', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjhhNjcxNzc2MTcxYmU0NTdkMzkzNTYzYzhmOGVjYWEiLCJvZmZlcl9pZCI6Im1heF8xMzMifQ'],
    'max_150' => ['7aaf96758b2cae11b0728fa512691cf8b7c81efc6c664b5d4f390378dfcd6cda', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDhmMmM1ZTBlMmM5NWNhMWViNzRhMzc3OWM4Mjg0NTUiLCJvZmZlcl9pZCI6Im1heF8xNTAifQ'],
    'max_172' => ['5e30403729ca7a0c8317f9634f8222d432a5fa4d89e5c5557a4c6b342a73037d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMGFhMzg4OTcwNjQxZjAwMjA0NWEwMGVhYjY2ODgxNTciLCJvZmZlcl9pZCI6Im1heF8xNzIifQ'],
    'max_173' => ['35ffddeb216cb0da48e7e0f525b7ae5460a3f74f212132e0e1c0b01ba56a12f2', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfN2ZmYjM2ZjczNmQ2NjFmY2Y1Yzg2ZGQ3NTMyZmE3OGIiLCJvZmZlcl9pZCI6Im1heF8xNzMifQ'],
    'max_178' => ['187bb4b7cd08a4917156277d79c752d05b65b336ac8aff1d2a1278a45e65f4a3', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWE4ZjBlNGQyNDgyMzI4YTMwNjU5NDdiMjE0M2EyM2UiLCJvZmZlcl9pZCI6Im1heF8xNzgifQ'],
    'max_195' => ['17b5f56ab2550ebb0d29e4c190546b719db639f9bd552e2b4713db52a97b8349', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzljM2M1NzZhMzMwNzI1OGZmOGUyNzk4OWExN2JiN2UiLCJvZmZlcl9pZCI6Im1heF8xOTUifQ'],
    'max_206' => ['58b0fede7311d716f8dd61ab77ea4b31102804bf3ad98a6c073c57487a548c41', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTRhZjVkYTQ3YzQ2MzA4NmYwOThlYjc2ZTJlZTg2N2MiLCJvZmZlcl9pZCI6Im1heF8yMDYifQ'],
    'max_231' => ['106ae86b534ec7fdb3b5da5b2dfdb6d31b79dbbc0e8abd3a26f31744be532088', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMWI2Yzg4NGRiZmM1YjRhY2IwZjJlOTEyYTZiMzU5NmYiLCJvZmZlcl9pZCI6Im1heF8yMzEifQ'],
    'max_232' => ['8a6c982e847db2e1b2a7fa9b12cd7d1ca8331eb06eb10eb866b1ce51a83cbb0c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTA4MjIyZTZlMDUyOWU3OWU2MTUwZjJmNzk3MjcwNWEiLCJvZmZlcl9pZCI6Im1heF8yMzIifQ'],
    'max_233' => ['ec33c754898f48f8bc57fc4271b267b1c6a65754de33a5520d55bf3b16238e14', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMDQ3MzNjOTVmNTJkNWYyZGVkNGIwYWRkMmMwMjcwZDUiLCJvZmZlcl9pZCI6Im1heF8yMzMifQ'],
    'max_236' => ['6c2febbd0b72c17f2da25dbc5dcd2fc09bcbcd09694a2a876bdd945e1151bb7e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjAyZTJmNjcxYzE4NjVkN2E0MmI3M2ZmODY0YjRiNjQiLCJvZmZlcl9pZCI6Im1heF8yMzYifQ'],
    'max_237' => ['f0e108816f6b19218284d14736b0a7636032949df711b08c5fb916f968ea5deb', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTk3MDY4YWE0OTEwM2VmNTA1NTc1OTZkMWRlNmQ3Y2UiLCJvZmZlcl9pZCI6Im1heF8yMzcifQ'],
    'max_241' => ['84b440a066035af413fe3d6b5965a61ae5fa179d77e671665f783ea9050a1eec', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTU4ZGY2NjYxNDA5Y2Y0YjI5MTcyNzkyZmU1Nzk5YzAiLCJvZmZlcl9pZCI6Im1heF8yNDEifQ'],
    'max_246' => ['53f01487c83b3c66408ce522043bb9fdb921225d4926fc09baad42f6f5ce0464', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNGMwN2Q3Y2MwMDc2NjMxMzQwMjdmNGFjNDlhYmIzY2YiLCJvZmZlcl9pZCI6Im1heF8yNDYifQ'],
    'max_247' => ['0f186ac36bce77c369d5f700e164c0b20030d7eb307d3831d7df9acf84dd4a8a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzY1Nzc3NGQ2ZjIxNzA3OTUzZDNlMzM0YjE1YjRiYjUiLCJvZmZlcl9pZCI6Im1heF8yNDcifQ'],
    'max_250' => ['3d85767fcbde4979e889b961e8cc91f9603a43b7a1371c1176a2fc638d46c37f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWE4YTVhNGEzMzUzYTIxZmZiMTk1MjI5NzliMjY0NWEiLCJvZmZlcl9pZCI6Im1heF8yNTAifQ'],
    'max_262' => ['bd965b3e0105530db889ee30bb7a4f536264e648ddf632af99ec0bc6bb61b6e2', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWU0ODQxNzA4YmJlMjMyNTA2MmUzMjYxNGMzMjQ2YzYiLCJvZmZlcl9pZCI6Im1heF8yNjIifQ'],
    'max_263' => ['554b8717ded650cc66fe730dd7535deb3a85b4622df0008a862e95d00671fecc', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjU5M2M4YTljYTk0M2VmYzEwNGIyMTg5NzVkOGMxOTgiLCJvZmZlcl9pZCI6Im1heF8yNjMifQ'],
    'max_265' => ['2051dd0ebd7406692bd702f392b7baf4f5693f1700681564d8fedaae7dd7ac01', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZTdkOTkzNDg3ZjljZTM2ZTcwMmViNzUwYjVmZTgwYjYiLCJvZmZlcl9pZCI6Im1heF8yNjUifQ'],
    'max_266' => ['c10762795a772385e1642471ef7f2ad4297bc7785b6bf7582151d6470d54da08', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWI5ZWIzMDFhYmEzMmI3NTRiMTAxZGJhY2QzNmUzNzgiLCJvZmZlcl9pZCI6Im1heF8yNjYifQ'],
    'max_268' => ['5555882061e808ed79e48733a5d77d2a843f1587193131efedd7da99316e05c1', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWQ0MGQyZjIyMTc1MzJhZGUxNDhkOWUyMTZlOGE0N2QiLCJvZmZlcl9pZCI6Im1heF8yNjgifQ'],
    'max_272' => ['cb403404934c65e1cc3a3eba7f92636354bdfc3ffff8b28ed935d300508a0338', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGM4MTRiMjQzYjdkMWM3OWY5ZDRjZjEwNDQyMmQ3OTgiLCJvZmZlcl9pZCI6Im1heF8yNzIifQ'],
    'max_275' => ['4901b1173150136acdad1ad3597a93e553b28eb68fcd6ee0f1492c0a889bce4b', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjU3ZjllZTg1NDI2N2JjZDlkY2FhY2JiMjE3ODk4MjEiLCJvZmZlcl9pZCI6Im1heF8yNzUifQ'],
    'max_280' => ['b38a5340c3973ee50871aefa2dd2e83c40555942638f9c5727c61767aa4a4e5a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGNiMTkyODIxN2MyYzcxMTdkN2Q5ZTAyNmE5ODk3NDIiLCJvZmZlcl9pZCI6Im1heF8yODAifQ'],
    'max_287' => ['f08827198899067ed11c7f53d38dc719e38d64d59618da4e74b347112a821038', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjY4MWU5NDczZDY1Y2IxZDU1NmU0MjU1NmNkNjg0NmEiLCJvZmZlcl9pZCI6Im1heF8yODcifQ'],
    'max_288' => ['23482878794cc0c40d3e591e60ed11808406a11b1738ac622bc683aec2cda355', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTI2OTBlYzc2ZmU5OWJjYjg0MmNkYzk1NTVmODAzMTIiLCJvZmZlcl9pZCI6Im1heF8yODgifQ'],
    'max_293' => ['102d9829d903f67d9df23a35c0c13fec2b26ae55972e6cfaf165a3c92cca8788', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfY2FiYjUwMmMzZjE4YmVmZWZkM2FlNTk5YzU3ZjlkMTUiLCJvZmZlcl9pZCI6Im1heF8yOTMifQ'],
    'max_302' => ['5cc5a2ddd3ae92bd4477bcb53cafb9a5ce841377796f980fa7eee1b96776aa37', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfM2RjNzQxOGMwZjgyYmQyMGU5Y2Q4ZjZlZGM0YTMzMDYiLCJvZmZlcl9pZCI6Im1heF8zMDIifQ'],
    'max_310' => ['8a1d9442d6675176f8f2489036171468b81e19299b1e0745e762bce4933c524d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMzk0OGRkNDIwOTc4ZDIwNzkwYTM1OGZjMDY0ZTAzNGIiLCJvZmZlcl9pZCI6Im1heF8zMTAifQ'],
    'max_352' => ['24351b3af1edf325098f16b31ffa2b0e7fac514c584e59777dc404dc3859536b', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNGM4YWQyNTRmNTZiMjhhYjg2NGI0NmRjMTFkZDFmOWYiLCJvZmZlcl9pZCI6Im1heF8zNTIifQ'],
    'max_358' => ['4b9be12b7bb10a10cad2299663c890338abfb7a8f1dc9c5014fc9129d8aa8185', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDQyYWE1Y2FjNjkxMDhhMWRmZjc2Y2I4NmNkZmZkMDUiLCJvZmZlcl9pZCI6Im1heF8zNTgifQ'],
    'max_371' => ['4bffc98c3caaf8f209339404700d080f7b53a8de9d47faae9337d88d20a361af', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWUxMmEyNDIyMmE2MmJiMmNjMTc4ZDNmOGMyMmJmNTIiLCJvZmZlcl9pZCI6Im1heF8zNzEifQ'],
    'max_383' => ['cef808553d6dddd7f4a26e86e304bbd913d19596075ea4aaa61af8d204e6dc96', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTI3ODQ3ZmQ3YmYzNDNjYzg1MjBhZjM3ZmY4MGZmYjMiLCJvZmZlcl9pZCI6Im1heF8zODMifQ'],
    'max_386' => ['58014976ceaedd6e817cf3c96331eda3d16f61b3505376d1a72a203fffe3de2d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfM2MwNTE0NTA1MGFlNzc3Yjk5YWRjMTZiNWJmNTFhNTIiLCJvZmZlcl9pZCI6Im1heF8zODYifQ'],
    'max_389' => ['b26e0483020026939566108e68c6e918761c783414ce6ca4711cfdcbd404b68b', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzQ1YTlmZGM4Yzg4MGQ4NzViYzZlMDNkMDA0YWVlMzMiLCJvZmZlcl9pZCI6Im1heF8zODkifQ'],
    'max_393' => ['b1a98d8351b3fc7cab8c1633bc6ff252bd99780d97cccdec37c156d186ce0156', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDlkY2M4ZDI5YzQ2MzRlNWUxMWM2ZmY4ZTJjYzQyMWQiLCJvZmZlcl9pZCI6Im1heF8zOTMifQ'],
    'max_408' => ['db73fb8df731b8385b69fa6b7c181d1c29570423755098bdd202724343d31e06', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTk1MjJjMjVlNjhhZWUxMTlkN2IxYTMxOGRiNjc2NjUiLCJvZmZlcl9pZCI6Im1heF80MDgifQ'],
    'max_416' => ['109bdf3afa0472876bebcbe9ec575113f7723eb11d1b973f63d1be0dd76d7402', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMWFjMmUzMzVjZjc0MGM0MWNiNzQyZmYzMzVlZGViMzYiLCJvZmZlcl9pZCI6Im1heF80MTYifQ'],
    'max_435' => ['95e7fa8bbc2c2ca4d197fe2d44319a054b6ae8c34102c3a312c455696cf5939a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNTg0YWJiMDAxYThhNjRkZmJjNjA5NTM2MmU1ZjNkNTIiLCJvZmZlcl9pZCI6Im1heF80MzUifQ'],
    'max_441' => ['914234178eaaa07fdc0f4ae5c666ca11a0c6cd5c49d443d37d6b2c4e5c09bd23', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTZhOTkxM2VjNjNjNzFmYzAzNTQ0YzYzNDJmOGU5MmQiLCJvZmZlcl9pZCI6Im1heF80NDEifQ'],
    'max_443' => ['5e28cb2fdc8ce3a8ffa5a8f52a44776666d9e9c85e56c7a03335ffc9c6cd9cf1', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZWU3OGQ0MGMxMjEwNGE5NmVhYjM2NDg3MzIxYTQ5ODEiLCJvZmZlcl9pZCI6Im1heF80NDMifQ'],
    'max_454' => ['261c5eeedc29f0365caa31bcf8186bf48e4a7acbc00a4830ecf7a9bd8d69e3ec', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjcxMjQ0ZTZlMWJkNmU5MWQ5ZmQ4ZWM5YzhkZjQ4MmEiLCJvZmZlcl9pZCI6Im1heF80NTQifQ'],
    'max_456' => ['cff1feb266ddae935da334f65e0c7de3d90c8d6e0dab64828920f14d82c29297', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOWM0NWU4Y2Q4NGMwOTRjNTQ4YjE0NWUyNjViNWZmZDciLCJvZmZlcl9pZCI6Im1heF80NTYifQ'],
    'max_465' => ['b64dc257b9e91dda3dd4485e3bef9f18537044e9aeae4febb877cbdad644eb18', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjJkNjEyNjUwNGNjNWY2MmZkNmU3YzE4ZDFkMzQ5MTAiLCJvZmZlcl9pZCI6Im1heF80NjUifQ'],
    'max_466' => ['5d244d766a0c6c19010fcb050cb3d0a1baf6c3a3096dec793475a13afdc96b26', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMmNlYmRjNDg2M2NmZmU0OTNiZmU2NWNmNDk3NDZiZTQiLCJvZmZlcl9pZCI6Im1heF80NjYifQ'],
    'max_476' => ['0e12f3ff1a590e008c8605460b2a2acc67881fff6ede2e50178403759e09c080', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOWYyMjdhY2IwNzA5MjQyMzlmMzg4MjNkZTQ0NzlmMTUiLCJvZmZlcl9pZCI6Im1heF80NzYifQ'],
    'max_478' => ['97f289245df5ff09a94ecc67b9268b0594668cbe1c1f5cd5830c255af2444eb7', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNTFiMWY2ZWNhMWNkZjkxM2IwNThlM2Q2NDFhNWNjNDciLCJvZmZlcl9pZCI6Im1heF80NzgifQ'],
    'max_483' => ['79b5df4ca2e09977207021cbe21a69f32dedde2c5b4c79051497ed06bf92710f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjM4MjczNDRlMjNiMDE2YTNjMDJkYTFkNjJiOTMxYjQiLCJvZmZlcl9pZCI6Im1heF80ODMifQ'],
    'max_497' => ['f9a37267a6760690036167a7dbe752bad1b759cf27a42b306c3cdae2b503d636', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGQwYzgyNjUzMzM3NjY1YmFhMDYyZjc2ZTIwMDczZmEiLCJvZmZlcl9pZCI6Im1heF80OTcifQ'],
    'max_498' => ['44434c9ae5aa747906a560dd625ab6fa44b4bdf5971bae5d26e8d83225747862', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDY2OTlkNDMzN2UxZmY4YjFjMWFkZDY1M2M4NWQyMTUiLCJvZmZlcl9pZCI6Im1heF80OTgifQ'],
    'max_513' => ['40cbde7b1fac9191ca24a60c77028fdf1d97c0fd6c97c0aa933fbd16577133f8', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzdmODQ2ZDk3NjFlZjhhNjIwZjlmMWMxNTM1MzUxNjUiLCJvZmZlcl9pZCI6Im1heF81MTMifQ'],
    'max_599' => ['f26b96a16a630af3547850ede8d3daf877eb23f8fc0f335fee7a2bbd0b7cbc1d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjRhZWY5OWRhOTJlZjZjZmQzYThjZDFkZDY1MTkyMjQiLCJvZmZlcl9pZCI6Im1heF81OTkifQ'],
    'max_632' => ['357aaca0920739316b648f39511c1f1b27ea8b5f108765a4156c1861322f3056', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDI5OTQzYThiYWI1N2U4OWEwOWU2Yjg5OWU5MzNiMWMiLCJvZmZlcl9pZCI6Im1heF82MzIifQ'],
    'max_706' => ['539c695a2ea3e3dc31539c821a8dbdd1a7852faa5f7eee28f60fcd745bbe68b4', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOGUzNDM1NDBmZGQxNTA4YjBlYjc2OGQyNTExNTY3YjEiLCJvZmZlcl9pZCI6Im1heF83MDYifQ'],
    'max_713' => ['f35bd2a4e7e52faa2394e73535beec8386372ced5aba288ebe06cbe2460fd48f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDAwNDgzNzEyYzE2ZjllYTEwZjBkYzgzZTM2OGFiZDkiLCJvZmZlcl9pZCI6Im1heF83MTMifQ'],
    'max_768' => ['d828a5f7140a27cb9bf86f3dfcc596cd4d721d016aba5bb926157663e59a8bcd', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMzEzNDNlYjgxY2RjZGJhOThkMTIwY2I5MjUzMmYzMTUiLCJvZmZlcl9pZCI6Im1heF83NjgifQ'],
    'max_932' => ['faa88915a3a380df34793133e9ec83c38a576e7246e89b0b02091bf53e8b575a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzliYmE3YTAwYmZmNDY5ODhiNmZjYWIxODQ3MjE5NDIiLCJvZmZlcl9pZCI6Im1heF85MzIifQ'],
    'max_948' => ['daa64b4fa8e46e8f1ddae54f0ae07b40a2d1d4ad29383182ff4db3855a53ef4d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZWJiNDYyYTEyOGM1ZTA4ZjJiNmExNGViNGJlZTUwYWYiLCJvZmZlcl9pZCI6Im1heF85NDgifQ'],
    'max_954' => ['eceb7e1875e973dd356095163beb6912af30d20a8afac009ad48e53b22036111', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZmIwMDhhMGQyYmI2NzkyMTdlNTg3MzlmNTc1MzFjZTYiLCJvZmZlcl9pZCI6Im1heF85NTQifQ'],
    'max_955' => ['335d47a06242026ee701a2bef460dec22b78e051741daefd672796f3f29bda66', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjM4MDc3ZjI1OGM1NGEzYTljMzUyOTA2OTNkNDcyOWYiLCJvZmZlcl9pZCI6Im1heF85NTUifQ'],
    'max_975' => ['d43f9f0e7480aec04c9f0867bed4841a7180f0ac22fe016c1f9af41036d37303', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYmRlZTRjYjMyYWE4NTY0YzkyMDdkOTkzYmY5YWY4YmEiLCJvZmZlcl9pZCI6Im1heF85NzUifQ'],
    'max_996' => ['4efbf93581625dba48cbdf6a0867280ad67e4c47df6f43181d3cd3d7a927772d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWMzMzU2YTA5NmY1YWIwOTcyN2IxNDBiY2YzYWIxOTAiLCJvZmZlcl9pZCI6Im1heF85OTYifQ'],
    'max_1032' => ['08f570846defb91ff2cc686cf72af26b00aaf4ba66992142db44ea22179ab8e3', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjlhOTZlMDU4YWM4YWVlYzc2NzY2NjFlYzMwNTcyYmYiLCJvZmZlcl9pZCI6Im1heF8xMDMyIn0'],
    'max_1033' => ['3c4f8c6955077ee1423f047353be3df06b574dee3af564551e2b19687e295b47', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDYzMTcyN2NkYmQ4YTlmN2Y1MmE1Mjg1OTI3ZTA4MzAiLCJvZmZlcl9pZCI6Im1heF8xMDMzIn0'],
    'max_1035' => ['f22d32f4dde11b31a4fd0e02350de180aad0b90d7111a871c2092ca6be14b2a7', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZmE1NjBmNTczZjEyZmEyZGExNWMxMTcxMTA2MTZhM2EiLCJvZmZlcl9pZCI6Im1heF8xMDM1In0'],
    'max_1055' => ['1916dc3aef0842b16d17ad3cd2d5cbbd24eaf0acb3128d2a8072582457e98a69', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzEwODVlYTM5NjRhNzhjMjMyMDA0OTUyMzZiZTU0OWEiLCJvZmZlcl9pZCI6Im1heF8xMDU1In0'],
    'max_1067' => ['5a6bf4476bfc52d4b3da0e29a4717e9fe6534e6e2c2e32816699b18b359ad6ef', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjJlYmMxYmNjNjFjNDE0ZGE5MDM4MjQ5MjNjODFhNzciLCJvZmZlcl9pZCI6Im1heF8xMDY3In0'],
    'max_1074' => ['f44bd18d5acbc8e7041a70a34749246aec4fbb9bcf3f2c690d71ce1fbb4a3b99', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDkxMDEwZTZkM2FiZWQ0YTQ0YWFlMmZiNmJhYWM3MzgiLCJvZmZlcl9pZCI6Im1heF8xMDc0In0'],
    'max_1077' => ['906afec7ad90d793f86c4b59d82d7a6f7ae03804e5c9055f7a730175e2b0904e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzM3ZGUyODA0YTI2NGFjNDc5NzRjZWQyMjYxYjcxM2YiLCJvZmZlcl9pZCI6Im1heF8xMDc3In0'],
    'max_1096' => ['690596a249d20a849edf18920552d1877e031893d08654071036aaa838e25f73', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZTUxNTQ5NDg1MDYyOTJiMGNjOWUzMzRhYTUxMTJjMDkiLCJvZmZlcl9pZCI6Im1heF8xMDk2In0'],
    'max_1100' => ['a6516f097c226a5b50e9865814b45c3aee4647491d47a103d0130fecbe4be6f3', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzYwYjI4YTExMTAwNDc4ZTQzNGI4MGZmODYwYzY0NWEiLCJvZmZlcl9pZCI6Im1heF8xMTAwIn0'],
    'max_1105' => ['2e90fdefc46894ed666ad9b42a0b48618ad5da0d361b85e390ab743296473921', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWYzMDdkNzU5OTcwM2U2MjU4NzQwNzc5YzIyNzUwNTUiLCJvZmZlcl9pZCI6Im1heF8xMTA1In0'],
    'max_1124' => ['82c23649a95b7bf4fc1257a730dd0f827989c7aa2faff484db9eedbb837eb090', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZTJhNzFkMGJlZjllZTY0NmQxZDU3NDFiN2RlNmNhMDAiLCJvZmZlcl9pZCI6Im1heF8xMTI0In0'],
    'max_1142' => ['22a4f50c37bf6c696ae3cb35059c8bf6d5158fd6cee12945c2dc924ddae2f458', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjkzYzg2YjhiYzlmZWZmYTUwNDhhYjY4NGM5MGYzNTgiLCJvZmZlcl9pZCI6Im1heF8xMTQyIn0'],
    'max_1143' => ['63b3aab6d3e6f9a8f8a0c6f56481d3f0211eaaa35308f63697e8d7e6884c2720', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjgwYzZhZjAyMWM5M2U0MTliNzcxYjY1MTFjNjRjNTEiLCJvZmZlcl9pZCI6Im1heF8xMTQzIn0'],
    'max_1146' => ['05cab12947a6732aebdf59ebff5fca36233f370ae02062316299b40e299b276e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjQyMmY5MTM2NTBlYWQ4OWYxNDNkMzY2ZmE4OWRhYWQiLCJvZmZlcl9pZCI6Im1heF8xMTQ2In0'],
    'max_1149' => ['f483956e9834ea21323eaacc8d477f98952af02be57430e1e15a81dda503b3ae', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNmE3YTE3NzBlOGU5ZjYxMDMzYjdhMzcxMzhjM2NmZDciLCJvZmZlcl9pZCI6Im1heF8xMTQ5In0'],
    'max_1151' => ['aa329572bffaeb30d4830a7c39763b18ce9ae608920261ac4dc741a2e91b2b3a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfODI5NmQwNTFhMjFhMTk3YmQ2YzllMzM1YjM4NWVkOGMiLCJvZmZlcl9pZCI6Im1heF8xMTUxIn0'],
    'max_1154' => ['2d3edec27f023cf13de3ffd38077cd7bee012d3bbb90532505cf64adacb89859', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMWNiOTE5NjAyZGU3YWNkM2ZhNWZhODI3ODAzYWRmNjAiLCJvZmZlcl9pZCI6Im1heF8xMTU0In0'],
    'max_1221' => ['d970cf748dad2bde858965379710ff46a8c2b78e5e67d96d0fe8cc8b6b9c9433', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDFmYjRmNmVlOThkY2NlMjc5MDZmZjQyODI3ZjljM2QiLCJvZmZlcl9pZCI6Im1heF8xMjIxIn0'],
    'max_1257' => ['d0aa550244b176b0019e7a8d6d4e30182c927a838801c3029d9f31c85485f10c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMDRlYmEzMTllNTBiODEyNDZlOGM4ZGQ5MDZhYTc0MGUiLCJvZmZlcl9pZCI6Im1heF8xMjU3In0'],
    'max_1260' => ['3a6069d4fdf0c86702e54fdad678ea8fcdc4e3e233dbbe33d14caead0e672f77', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMzc0NjU3M2NkODkzM2QwNTllM2E3NzVmZGM3NGZjMGQiLCJvZmZlcl9pZCI6Im1heF8xMjYwIn0'],
    'max_1313' => ['7bae472992c135fc212d0379fa1faf9c445e40e3c5f3acf2df8d9a43e5dd3bc1', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMzlkOWM2M2Q5MTk4OTc5MGM4YzI1NzBmNzkzOTVmYTciLCJvZmZlcl9pZCI6Im1heF8xMzEzIn0'],
    'max_1334' => ['458a47da22118dab3fa039358ef29b0caf106db29d63733e42152a35409bb68b', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMDM0ZWY3MjBlMTQzYjJkYzhjNDM2YzA4YWY2YTVlNmMiLCJvZmZlcl9pZCI6Im1heF8xMzM0In0'],
    'max_1336' => ['366b154cd3f67411a9af4c15e31e64f2ecbaa3d9089f8617c0e2efdb2f38964e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDcwOTJkMGVjZTYyNTY2NTBkMDg3MjU3YjI2YzRiMWQiLCJvZmZlcl9pZCI6Im1heF8xMzM2In0'],
    'max_1402' => ['cd0ad97f33613dee73b040cd26e559b0e96f0e81ae3d54d74fb54d692dc1a136', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfODI2MjQwY2YyOTAyYTRhMzk0MWQzNjg5YjZhYzZlMTAiLCJvZmZlcl9pZCI6Im1heF8xNDAyIn0'],
    'max_1420' => ['6b5d1eab268357d38afa1deea063b14f3ff2946e3a89e1a1a7661a0b17488421', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfODNmYzU3ZWQ4NThiYWI5YjRmN2U1Zjk3MGQ1MDczNzkiLCJvZmZlcl9pZCI6Im1heF8xNDIwIn0'],
    'max_1421' => ['0d7a999535d16f1c78f14821ba9de65ced49219901b80ed2a2c1e71a45c01225', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTViNmZiYzAyNzc0ZWUwYzI0MjVhMDNiNzM5ZGZjMGEiLCJvZmZlcl9pZCI6Im1heF8xNDIxIn0'],
    'max_1429' => ['5cec9be4018aecf8bb02d3e72fc7b63e3bf002cacf04aa931e435b2da1e87b0a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTJkNTViZTI4OTM5MTU5MzM0OTllNmM0MzJhYzIxYWUiLCJvZmZlcl9pZCI6Im1heF8xNDI5In0'],
    'max_1439' => ['a52ed011c5174a0e6793939b475d82624e2982afb18c9094f6ca7f4b27f41245', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZTVjYjZhNWRkMjhiMmFjYTdlNjJjNjFkZDkxYTRmNDUiLCJvZmZlcl9pZCI6Im1heF8xNDM5In0'],
    'max_1451' => ['62d91924ff2409b93230ccc55881fcc95dc1534c568603e45a6d14b43afbed50', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzM3MjRjODFkNmVjYzJkN2Q4ZTA0NGVlZTIyOWE5Y2EiLCJvZmZlcl9pZCI6Im1heF8xNDUxIn0'],
    'max_1569' => ['981a6a5c52eff1971ab236990cfb3b567444e6799d37f7c8cd1191b9bf1c3d7c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjc4Y2RhZTliYTRlYTJhN2JlMmRiOWEzZDU5YTNlODEiLCJvZmZlcl9pZCI6Im1heF8xNTY5In0'],
    'max_1588' => ['93fdfe4b5b16279bf78e2add7cca85ea9f8710951faefe3cf97fd7582bf27134', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjQ4YTRhZmFlODBlMzI0MDFiMGQ3ZjgwYjgzMzU4MTUiLCJvZmZlcl9pZCI6Im1heF8xNTg4In0'],
    'max_1589' => ['03c828e5a45d5150436f69450e0aca194dbbde41e6f39382fcbc066374fce04a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfN2U1MzA4ZGM0MjIzMTE1NjlkMjdhNjhlZDVhOWE2MTgiLCJvZmZlcl9pZCI6Im1heF8xNTg5In0'],
    'max_1647' => ['3b6c61acf425995d1fdc7099185e3ceb7b784da59f97db5d6753df3cfa3f60fb', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTEwNDU4NGQ4MjA4Njk1MzYwODhhMzk0NjlmZjM4ZGYiLCJvZmZlcl9pZCI6Im1heF8xNjQ3In0'],
    'max_1959' => ['05eaa6f8a75a30be5269aab959156f961dfa7d2a9f0087fc18e249ddea61933a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjM4MjQ3Njk4ZTEyMDJlYzhlY2MzN2Q5ZjMxY2NiN2YiLCJvZmZlcl9pZCI6Im1heF8xOTU5In0'],
    'max_1960' => ['eaf6d981b917c0c7f3c54117aafd0621b7154441f8c2eebe2724d9fafa1969f3', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDM0ZjlhZDNhYjBjMTkxYWFkMjAyNWUyZGYzMzZjOWQiLCJvZmZlcl9pZCI6Im1heF8xOTYwIn0'],
    'max_1971' => ['442d466d1fd9d40bd6b954f877e308adeb482b78127bed0bd11016a96df3d890', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMGNjNzcxNjQ1MDA1Zjk2YmZkZGRlNDNiYTk5OGQ5MTgiLCJvZmZlcl9pZCI6Im1heF8xOTcxIn0'],
    'max_1972' => ['5b71a2b5b2d4a12850ff3b73845b6cce7e7feeb44959b795ac7b2bd0cd8f701c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTAyMWNlMGZjYzg2ZWU0NDY1Zjc3NTliOTczMmIwM2EiLCJvZmZlcl9pZCI6Im1heF8xOTcyIn0'],
    'max_1981' => ['151981edf3ff82aac8eb71dfb44b1cca8d805ebc9eec5d2f62c7aae47b8716fa', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMmM3ODUxNDUyODdiOGMwZmY0YTM3NjY1YzU3Mjc4MmYiLCJvZmZlcl9pZCI6Im1heF8xOTgxIn0'],
    'max_1983' => ['ac83bfadc91696e212b6538fbed7db3416c810cd32c9b37a6af9e4714280438d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfM2UzZjgzY2Q0MGZhYzdjNDRhMDllMmRkODM2YzNiNjkiLCJvZmZlcl9pZCI6Im1heF8xOTgzIn0'],
    'max_2219' => ['32d8cbab6e2cd4215d58d0cdf3a43767e5af76ba0681c675cb2f0a794b99a881', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfY2Q5NjI3OWJlZDQ0ZGQ0ODdjYWU4OTRmYjZkZTQ4MTAiLCJvZmZlcl9pZCI6Im1heF8yMjE5In0'],
    'max_2435' => ['6171214fb5e36090aaece379079e12e2a61ae7a9d026a8a6766daaee476cd834', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMGZkYzdlZDUyZGVmYjIzNzk0ZDQyZTZhNzA1MDI5NWMiLCJvZmZlcl9pZCI6Im1heF8yNDM1In0'],
    'max_2436' => ['4c8c1a9d5a4075d49b0d833b5a131c389328c45eabff5e7a66aeae21e5ec0c6c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMzk5ZTdhY2Y0ZGRiMzc5NjFjYmMxNGRmMDkxMTQ4MzkiLCJvZmZlcl9pZCI6Im1heF8yNDM2In0'],
    'max_2457' => ['00f9f56560e39962806b137a3acbf5a5de93ba1ef23181ba963bcee46b03b7a8', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNmIyZjY2OWYyNGFjNzEzZDFhZDg2MDY0MWU0Yzc4YzkiLCJvZmZlcl9pZCI6Im1heF8yNDU3In0'],
    'max_2458' => ['2a2b2e17a5b77a07386b712ef799ad07f36f76016f1ce6cf22e5e400a80f98f4', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjFiNGIwMGUyZWY3OTZjOGMwMGQyOTA2ZjRmNTFhNzUiLCJvZmZlcl9pZCI6Im1heF8yNDU4In0'],
    'max_2460' => ['4d689b27a08a23dd9a617bfb189d37ea587d2b6af8e427da15d4474c566feba1', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWFkN2ZjN2M3NTdmODY1ZjA2MTE1YTRlZWIwOTAwYjAiLCJvZmZlcl9pZCI6Im1heF8yNDYwIn0'],
    'max_2470' => ['bb84832ac6f667bcd6d1bb0613e3020725c0658d8c6e48446e60591898606a4f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjY0OThkNGI2M2Q5YWJlZDVhNDQ4MWZmNGE5ZDA4ZjciLCJvZmZlcl9pZCI6Im1heF8yNDcwIn0'],
    'max_2478' => ['d92c695ce68bae4d4f5ec15ee45b9448b5619294b5ed90adf88a12f27c821b8b', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjk1ZWY3MzUyZDRlNTg3MjUxYzk4NWNmNmM2NDYzNDUiLCJvZmZlcl9pZCI6Im1heF8yNDc4In0'],
    'max_2519' => ['6ab826549fc403638561f58bdf5ff0728e535f7288789fc32520d1dd9ca69ffd', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjhlNGQzOTg0ZTM2ZDk5ZmQ4ODIzMjBmNTEzYzQ2YzUiLCJvZmZlcl9pZCI6Im1heF8yNTE5In0'],
    'max_2522' => ['7183d0d0757a1b95d729ffcbf217f8eac406f2f059fe19f60270f4d2b8d9ea07', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjkzMTZmYmZjYjAxNWNlNTUzYWQ0ZGU3NTYxMWM1MzYiLCJvZmZlcl9pZCI6Im1heF8yNTIyIn0'],
    'max_2559' => ['e0f7d3663bff5f1a52cc78614bb94ba37d479778a16aa2408a7f898a7a5b7820', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjEwY2E4N2M4NjVhMjU4ZmRiYjcxMjAwODliZWMwOTQiLCJvZmZlcl9pZCI6Im1heF8yNTU5In0'],
    'max_2575' => ['e67dd58dd5753bcef4a0d51efa27dd52cb73e4d0098f90bfc5ee616ade7c0ce6', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTMwY2JjNTM4NjJkMDYwMWM2YzZkNjQ5ZTZhOGNhZWEiLCJvZmZlcl9pZCI6Im1heF8yNTc1In0'],
    'max_2588' => ['e9ee3005d23d56cb8dd0a5c16dca0e33ed7858756569fb45101b9a6583366616', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzMzM2E3ZGFhMzkyMDJlYmVlNWM3MDFhYTQzN2MwZWQiLCJvZmZlcl9pZCI6Im1heF8yNTg4In0'],
    'max_2794' => ['ce6f4c27564d7cdb95be42933834d76811b17ea34a88ea2661592728ab202332', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjBmZDNmZmNmODNlNjAwYjdlMWUyMjQ2ZDNhY2MyZGMiLCJvZmZlcl9pZCI6Im1heF8yNzk0In0'],
    'max_3415' => ['392ce8ee3f8ff792a3e82a7718dcbefa4890d34725b8fd6783549d92c29f177e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZmRkNDA4NjljOTZmOWRjZWQ3NGU1ODUwMmM3MDk0MTgiLCJvZmZlcl9pZCI6Im1heF8zNDE1In0'],
    'max_4054' => ['71a5f35ab2e4127ce3c1ab3bc5bfe539d219842e0cdf5bf5e9f0f2585dd3dda7', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTA1MTAwYTNlNWNjYmI0YjU1MjRhODNjZjM4OTJhNDAiLCJvZmZlcl9pZCI6Im1heF80MDU0In0'],
    'max_4060' => ['1e8fa2579fd41a1116368582a782598083b53d160a4869a49f63edfa9bee71ed', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWU0MzM4NjY0NWQxMmM4MjZkNjYyMWUxNzFlMDBmY2QiLCJvZmZlcl9pZCI6Im1heF80MDYwIn0'],
    'max_4074' => ['df6b5c7efd8c51a7cb2fe4add1984f6be13c66a388b79460f50d71178974566e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjU1NzkxN2NkNmNhNjI1MmIxZTdmYmZiNjQ0MGMwZGIiLCJvZmZlcl9pZCI6Im1heF80MDc0In0'],
    'max_4091' => ['77933aab9d5500a0a45325c95470485a06e61747afd917ff6e6dea1977e09167', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMDliNWE0ODZiZDJiODU4YTIyYTE3MGY0NDNjNjI4ODYiLCJvZmZlcl9pZCI6Im1heF80MDkxIn0'],
    'max_4191' => ['b1f8df20c4825d8599f17e34be7a84bdcec4dd17e967b4b88064571f949f341f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMzI4YjM3NjViMmMyMTgxNDU3NjViZjYzMjI5OWFkNjQiLCJvZmZlcl9pZCI6Im1heF80MTkxIn0'],
    'max_4270' => ['d2dbc9559368aaf9d13d9bef2a291a10db20ebf45a65333e523a730b8850ec8e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWE4NWQ0NGJkOWU1ZDAwNjQ5NzAxNzk3ZDFjZTMxMmQiLCJvZmZlcl9pZCI6Im1heF80MjcwIn0'],
    'max_7458' => ['bdbcdd9f758488011d7433c3b08563399153094207f24bdcd460d13eea88b22a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjZjODExNzZlNzBhNTk3MjEyNDI4NjYzNGQ1YjM1ZmIiLCJvZmZlcl9pZCI6Im1heF83NDU4In0'],
    'max_8020' => ['f68239f9b65c7b5e82f74a32ab480a970028abc4f3fd8ae8a12472f4c149721f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWM3MzQyZTA4MmVkZDVlODg2YjdiZDFmYTkzOTBmYzUiLCJvZmZlcl9pZCI6Im1heF84MDIwIn0'],
    'max_8094' => ['1e3e17ea422dc4e5207fc31c8fb3988f8cb15cb1b53840143ad384ca4b5bcc08', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDQ0ZTBjMzAxNGUyMjgwYTg1NGNhMjJlMWYxOTI0NzAiLCJvZmZlcl9pZCI6Im1heF84MDk0In0'],
    'max_9321' => ['24e5fba8aed074e7b3333b6642474c98133a15e6280888ac5ff992772b691df5', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzQ1OTE4NjA5NTFiZDg1N2RiYTczNzAwNmZmNjE0YzkiLCJvZmZlcl9pZCI6Im1heF85MzIxIn0'],
    'max_9373' => ['e222a7fc7ed26e82fe516f5ff4e18121b97e5726cbe87e44a83eeae3105ac5fc', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTg5NGY3NmRhMjRjNzZhZTQ2MzdjZjIwYjgyMjkzZGMiLCJvZmZlcl9pZCI6Im1heF85MzczIn0'],
    'max_9374' => ['0275d856883fa563046d14f41b2910a8c4caf267dd60e94fd3027a28d6fb5418', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzc4MWZkMzgyNjk3NDQxZDM3YTQ0NjJkMDRmYjQ2ZWIiLCJvZmZlcl9pZCI6Im1heF85Mzc0In0'],
    'max_9434' => ['a525f37c8488fd3fb207be2e01b3c379d6c11c4ed407607082ed4393b2b725e7', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNGIyNTI1OTQxNWI5ZDQ2M2FlYmQyMjc3NGY2NzU3YmUiLCJvZmZlcl9pZCI6Im1heF85NDM0In0'],
    'max_11791' => ['0c71826501f0426f0d9ed2d357047637a036516634da4b3290593721d7c5b2ce', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzM2MmQyNjk3MGY2YmZmZTUxMmQyY2NlZDI3YzBhNTQiLCJvZmZlcl9pZCI6Im1heF8xMTc5MSJ9'],
    'max_12112' => ['aac5723900a488ab434efb8a97a1aeffd11b52cb305b0d9a7983958749644930', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTM1MTY3NjgzNDljYTBiNmRjM2M5ZjIwNTBmZmM2NjEiLCJvZmZlcl9pZCI6Im1heF8xMjExMiJ9'],
    'max_12114' => ['47060d2693d0b4ee39e54c850c2eca9b6546256284b7227dbd1e45466d9fef50', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTQxMzhkZmUxNzE0YTY0MzYxOGY2ZTZmNWI5ZWQ2ODUiLCJvZmZlcl9pZCI6Im1heF8xMjExNCJ9'],
    'max_12117' => ['12b7af0a9a89b257bebb2c2920c33d0edc19f9b088840aeb8b9dc6c92a89096d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzBlZDUxZGFlMTExZDU0NDJiNDFiNWEzMzlmYTE5MTIiLCJvZmZlcl9pZCI6Im1heF8xMjExNyJ9'],
    'max_12119' => ['d5f5a36528e54f31313eb25cbe1f614c0cb7036638d569fdc9af4642a7550488', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNmFkMTdlZGZkMGM4YmYyYWM5ZmZhOWQ1M2I1NWEyNTEiLCJvZmZlcl9pZCI6Im1heF8xMjExOSJ9'],
    'max_13870' => ['54578a8aecdadf59f85d0c031a8f902eec8637ad5307e64d8009e6de38bfeb5b', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMDg1MjNlNGE0MmExY2EzOTVjZWViZWQ0ZTdlOGUxMjYiLCJvZmZlcl9pZCI6Im1heF8xMzg3MCJ9'],
    'max_13872' => ['0d51a3cbe273e4ec2ddc2f06fce6cf6a54ea1173c7a876857c064c574e92abde', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfODU4YjU2YjJhNmI5YTRkOTRiOTFiOTMwZGE4YzBlMGIiLCJvZmZlcl9pZCI6Im1heF8xMzg3MiJ9'],
    'max_13873' => ['c06f92a0e335eb127433751c38889bbf70901a737f3484d6cae6842d686fc565', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjIzNWZlNjFhZTA1ZmRhYzBlOTY3MTIyZTdjMDdmOTkiLCJvZmZlcl9pZCI6Im1heF8xMzg3MyJ9'],
    'max_14135' => ['8afd3dea4cb183f01cffc2c38b7a27d28573a3b51f058fe024451bfcc6aa9547', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZmM3NzA4NTA4YjY1ZjhhYjAwYWRiOGJkYTZhZTJhODIiLCJvZmZlcl9pZCI6Im1heF8xNDEzNSJ9'],
    'max_14140' => ['a48a9312b6a82a1293eed0ff7b3823132229c54cd54b9dc13bbb509859d67218', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNGM2NjliODQwNDI5ZmFkZjU5ODk2ZGI4ZWNhMmU1ZjUiLCJvZmZlcl9pZCI6Im1heF8xNDE0MCJ9'],
    'max_15693' => ['33d7de057ce16fa68d4a42b9e236c518c8052b26e8367a480adb6abc43cc0a54', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTEzNDlhZjcwM2Q2YWFkYTFiOGE0NTlkNGEyYTZhZmEiLCJvZmZlcl9pZCI6Im1heF8xNTY5MyJ9'],
    'max_15873' => ['e271b4f5bbe74451948eeccb2646e7291ff2571f38b368fc5c7fbcb1825f0719', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNmQ3ODIzZDI4YTE3OTdkZWY5OTE2NGFmMGNjMDQyODgiLCJvZmZlcl9pZCI6Im1heF8xNTg3MyJ9'],
    'max_15879' => ['ac54caa242cbced437c35c2371d6137a4ef0abfb4b7289eb4823e1e843d3ecb5', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjIwYWFiZWZiMGRmZDlmZTY1NzA0NDZhY2UyMWI1M2YiLCJvZmZlcl9pZCI6Im1heF8xNTg3OSJ9'],
    'max_20288' => ['233f815f03ccb347e3138ee4e9d79fdf389b99b04b146658cc5798116bae3180', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjcxZGJjYTBjMzNlNWU3YjYxMDE1OGJhN2UzMWJjZTIiLCJvZmZlcl9pZCI6Im1heF8yMDI4OCJ9'],
    'max_21475' => ['536e1dfed0c5394baeb91ca526dd9d9713c6b42a36d42934f711ad2ee814001f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTZlOWY1NzFiZGI5MjlkOThkY2EwMDJhNTQzMGE5NTkiLCJvZmZlcl9pZCI6Im1heF8yMTQ3NSJ9'],
    'max_21817' => ['f4fe3f9edaf21802134d00e5e1c588062ccc9a054baa1a61d6cbcf3d3351846d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTQwYjczZGI4NTBiMjU2ZjRjY2JkZDRhMmIwYmNkZmQiLCJvZmZlcl9pZCI6Im1heF8yMTgxNyJ9'],
    'max_22791' => ['02b6d6b26f088382759ac13efade13713237ecbd46ae0c8edc4b14cddb97f7af', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjNlMGMwMDBmZmNhOWU3YTNhNTEzNjVjNTNhNzkxZDciLCJvZmZlcl9pZCI6Im1heF8yMjc5MSJ9'],
    'max_23283' => ['bba0bec03dac4c3bc6574376072892b3758885ec3807a7c25bcfd01d88ed15e7', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDQ2MjdjNmNlZTM0YmYzYWVhMzE3Nzc5NTI0NzUyN2QiLCJvZmZlcl9pZCI6Im1heF8yMzI4MyJ9'],
    'max_23723' => ['e1a1d8cc80156304f8d6d1d417a751d3943d3f717a868945bac42c1edb0e5565', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWNjNjAxZTIxNThiODVmM2I4ZWJkYjM0OGI2NGIzMzMiLCJvZmZlcl9pZCI6Im1heF8yMzcyMyJ9'],
    'max_24898' => ['4024e49c904631798b80b2c644089ea87503162e4554339f1dd39ee516b5cafe', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDY4ZGY4MTkyNzVjMmRkMmEwYzFjODg4Y2ViNDUxZTMiLCJvZmZlcl9pZCI6Im1heF8yNDg5OCJ9'],
    'max_24909' => ['44edcc77904f0199e22ff57a203a351fb97a79c69dc96fb641d771ba75e00706', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzE2NDkwZjA5M2ViYWNiMDY5MjcyYTJhYjRkYjY5MzEiLCJvZmZlcl9pZCI6Im1heF8yNDkwOSJ9'],
    'max_26844' => ['42b9b8acd1194c662c04c584dfdcf8452d4cca11f4006898fd4cfe574aa5dae9', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWY5NzQ2MmVkNjY2ZmFhMjE3Zjk4ZTg1ZjM2Yjc4OGEiLCJvZmZlcl9pZCI6Im1heF8yNjg0NCJ9'],
    'max_27426' => ['91a3d6d1b87960f8f71078817c324c7dde9d50e89a14efd0617de9a73bbb0a8e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfY2Y3M2MzNTFmOGE3OTY4YWU1OTkzYjdlOTdiMzY4MDYiLCJvZmZlcl9pZCI6Im1heF8yNzQyNiJ9'],
    'max_27652' => ['4620bd4395b7366f647968ba0d61801238be460ee7ce0ceced957751ccc0bdee', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTU3YmZlZDM4N2ViMzQyZTZlZjNkMWNmYmRhNWVjNzkiLCJvZmZlcl9pZCI6Im1heF8yNzY1MiJ9'],
    'max_28272' => ['017ac9ff5d3ed833e0b5815c92466280aeab8ace65b6dcbfb427927ec57fbe59', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGM5N2ZjY2RiZWFlZTU3ZmFiYzM3ZTI2OWI2MDllNjEiLCJvZmZlcl9pZCI6Im1heF8yODI3MiJ9'],
    'max_28327' => ['dc5ed795fa09ddec73d19fdcd3b25d133c0c655cf2893ab37b9c380653b1ac6d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMWRkYmYxODNkYjZkNDBmMTE1MjNmNDZmMDMxMGU4NTEiLCJvZmZlcl9pZCI6Im1heF8yODMyNyJ9'],
    'max_28460' => ['31cb889b68274e4a8536259f40d2b1cf26d9d3ecb119c2d527a5f6ecc2349b01', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzhlM2VjN2RhOWJkZTZiMTFmZTA3YzdhZmQ5YzRhYWMiLCJvZmZlcl9pZCI6Im1heF8yODQ2MCJ9'],
    'max_28509' => ['46dde8662c836b982f86963b27d4546596f933e8c715ca7fa730bdc535910b87', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTcyYzA0MGJmN2EzMmEyZWE0NWU2MmE4NmUwZjBiMWIiLCJvZmZlcl9pZCI6Im1heF8yODUwOSJ9'],
    'max_28666' => ['268a5a03c253c5678b57ff7aa9b0b1cae2b2481e8ec8fb28359eaa9ff53b2b8c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzQ2YTk1NzMwZjBlNjdlNGFmNTM1OTVhMDgzY2JlNWYiLCJvZmZlcl9pZCI6Im1heF8yODY2NiJ9'],
    'max_28704' => ['bda1241487cbe563c44e8a07c89d6644ec0ae33c64d101042ef5248a4bfb96e0', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGMwMWM3OGUxOWYxY2VkMmQ0MjNjZmNjZjIxMzMxNjMiLCJvZmZlcl9pZCI6Im1heF8yODcwNCJ9'],
    'max_28754' => ['f7798aa20b852182ad0eec84b1b6915c4fc5c08e168fa77b3c7b9769ea7c61e6', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWJlYzRlM2ZlYmMwMmZlOTdjZjZlZjE1NWVhZGY4YTciLCJvZmZlcl9pZCI6Im1heF8yODc1NCJ9'],
    'max_30158' => ['73e04de21d5d8506ab8a6c30f0d90f61bfea4bfcdf0ea762165d3bd1585eed42', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjAxMDBjZDBlYWQzYzM5NTYyNmRmOGM4NWExNDEyYjkiLCJvZmZlcl9pZCI6Im1heF8zMDE1OCJ9'],
    'max_32322' => ['7acca50b2ff1210d06f0ae364a8f9c9b11db49913711e0c63cf264fa44be7099', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfODljY2Y1MjU1NDhiYzA4YzkxYmUxNjU2MzAyNjc3NjciLCJvZmZlcl9pZCI6Im1heF8zMjMyMiJ9'],
    'max_32342' => ['e5fca0fa04d68f6231d0d7475a6145304f4fd8babdb22b239c84f08d43a36a60', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzJjNjMzMTBiNDAwY2MwYjQ4NWNiODYyZTJjYjgxYzkiLCJvZmZlcl9pZCI6Im1heF8zMjM0MiJ9'],
    'max_32575' => ['f4be47f31d0c15dd03bacf1e21c2c66ee7416fb2e8de1e436687642db250fcbe', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWZmNWY5MjI2NzE2MWVjNDczNzM4YWZmNjI2N2QzYTciLCJvZmZlcl9pZCI6Im1heF8zMjU3NSJ9'],
    'max_32577' => ['b793902217f038c10ac5039d6ba27dce654e666bac40d3ac54c9866c385ccfd0', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGFiNTA2NmRmZWVlOWQzNzI1ZDk5MDlmZDRhYjY1ZWMiLCJvZmZlcl9pZCI6Im1heF8zMjU3NyJ9'],
    'max_40222' => ['1cc45e830fcf4894b59e929db3ec03583cfb122ab672adc2fb6fbfe6aa5b3c20', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWMyYjdjNmFjOTE0M2EwM2NlMTkzY2YwZTVkMzFiMjQiLCJvZmZlcl9pZCI6Im1heF80MDIyMiJ9'],
    'max_41149' => ['f53d67440f483fa46814b4c87b85f0a352b5651a78404e357e8d71df71a3d42c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfM2M4YzJlYTgwODE0MDg1ZmM1OGVhZjg4ZDYwNDY4ZmYiLCJvZmZlcl9pZCI6Im1heF80MTE0OSJ9'],
    'max_41495' => ['65e1cb710e6c3cff5611f8c112882f150a4fbffd133a5a4d0c9b12f3058a3796', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjhkOWQ5ZDliNzlkYWRmNWY4Nzc2YWVhZjllOTgwNzciLCJvZmZlcl9pZCI6Im1heF80MTQ5NSJ9'],
    'max_43204' => ['cf399f86b5111d2b05841d542b422178289a1c122322edb367edbf75d60c978d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZTE5YWUyODZlNzBhZmUwMWY0NzNjZDkyNTE2OThiNWUiLCJvZmZlcl9pZCI6Im1heF80MzIwNCJ9'],
    'max_43689' => ['fd2199b2739fd807aff03f6d25812a6c7cea69a8aafd464608cb7ea6a9f0c61f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjgwODFjNzI0YzEyYmJiYjk0NTEwYjAyNGE0OTQxOGYiLCJvZmZlcl9pZCI6Im1heF80MzY4OSJ9'],
    'max_45496' => ['50e6bc329868333355c29c0a247e1ceabfd1ab21af55f671719e5d44f18b110d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGFiNzI5M2M4YzNhZDhiZDZjNDZlMDk4ZjU4Yzc1MDciLCJvZmZlcl9pZCI6Im1heF80NTQ5NiJ9'],
    'max_46670' => ['9df5c3ca0d6d5840211ffb868d90ed4efb7c94288ae789dbf444cb29951957e1', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWMwODEyNThlNjA3YzU2MWQyMjBkYzRjZTBhMzljMTUiLCJvZmZlcl9pZCI6Im1heF80NjY3MCJ9'],
    'max_46672' => ['66ba96f042ea8576f7eaf480cfbb5f1ddc67c80e2ebe80bd0b5bd2071fab9ea8', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZWFiMTVkZjBiMjVlYTYzMmM4ZGM0YWI0YzZhYTkzN2YiLCJvZmZlcl9pZCI6Im1heF80NjY3MiJ9'],
    'max_47025' => ['1477fb6784da483f7b14ee357d866a273a63393c65677823247104e586b86bb6', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNGRiZDNiMmQyMzkwNzY2NjEzNjAzMGI1ZmNlMDdlMWIiLCJvZmZlcl9pZCI6Im1heF80NzAyNSJ9'],
    'max_49084' => ['5c0591ec8624d4791cbf83264223e496a25a0dcb8d28db48cdffbda841ed66b3', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTM3ZGQ0MDg4MGI1MDNlOTVmMGY3ODQxNjA3MzRiMjAiLCJvZmZlcl9pZCI6Im1heF80OTA4NCJ9'],
    'max_50624' => ['91766128b2d0796e3c2d225d579ccfa18e251b3bcb87f248462649feed0b05f0', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMmMxYmM2N2YxYmYwNDhkMzZmZWFjYjlmOWJmN2ExZDkiLCJvZmZlcl9pZCI6Im1heF81MDYyNCJ9'],
    'max_51238' => ['e0218fffe270639b0e1c0eeae1bf30697ea9ffb5d32e1ce2234ad285fd0ee106', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZWQwMzRmZjYyNmNhN2UxMjczMWZjOGNhN2I4NjFmMWQiLCJvZmZlcl9pZCI6Im1heF81MTIzOCJ9'],
    'max_54193' => ['d37594d08402382c437fd0c59bc98a23a1fb81e6a2f86ae7761aa08b1701b70c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZWI4NTA5YjRmMmMxZjkxZTg5YjYzYmRiYjEzNjFkNWYiLCJvZmZlcl9pZCI6Im1heF81NDE5MyJ9'],
    'max_54605' => ['efa1bb47e2b53f295bf21f310bd887e972ed163638466ed88be45d9763913535', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMmIwY2EwNzUyN2JhMTM5ZTU3ODg5NjY1ZTUyYmE5OWEiLCJvZmZlcl9pZCI6Im1heF81NDYwNSJ9'],
    'max_55511' => ['5110fa4b2408f425ba0ccd9670d8038bf225ebec79bfbd2fd2461c25c83297fc', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWZhY2ZhNGRmY2UyNzRjZjdmYzZmYWIwOTYxYjQxYmYiLCJvZmZlcl9pZCI6Im1heF81NTUxMSJ9'],
    'max_55574' => ['8843e7ef276bcbd068360a9f852498637c5f270bad0322c33cce9425b2f8d312', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGIxM2E2YmJlMTUwZWY0MmU1OGJhNGU4NzUzYTAyZmIiLCJvZmZlcl9pZCI6Im1heF81NTU3NCJ9'],
    'max_56092' => ['1ae2c56d183e86becc78ff7fb72a8ddaba2057c7b0f0bdf1dd364a9d68667c5a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTRmNDQ2MjYwMzRkZTRmMzAzMTAyNTQ0ZGM0NTZmNWIiLCJvZmZlcl9pZCI6Im1heF81NjA5MiJ9'],
    'max_56236' => ['8da85926d09ca132d300518456c6ec205e3689c7221d85ebd4ad910843b8bf38', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDE3NmE5NWQyNThkNmU5ZmU1YWNiYmYyNmMwYTExYWQiLCJvZmZlcl9pZCI6Im1heF81NjIzNiJ9'],
    'max_57028' => ['8e73f26059848059bb982b415e5b4f8f8225d8458f434d40c5bedb1cec30e30b', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZTQ1ODFhMWIzYTJmMzNlMjBhZjM5MDg3ZDVkYWNhYjEiLCJvZmZlcl9pZCI6Im1heF81NzAyOCJ9'],
    'max_57650' => ['89a7a9cd599adb485e0214f40f3a5e8f1d7afdc2ff80260c77b5939f4b10fa38', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOGE4YjVlNmM2ZTc0ZmIyMTczMTVhNDdjOTNlMGI2ZWMiLCJvZmZlcl9pZCI6Im1heF81NzY1MCJ9'],
    'max_58088' => ['181b6f14f2058e711dfdd6d96781f83303861d932e9b32f8de4740ebc28316f2', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzViODcwMWE4NzkxMGQ4YWQ2MjM5YTgyMTI2NTc2MDIiLCJvZmZlcl9pZCI6Im1heF81ODA4OCJ9'],
    'max_59114' => ['007560eaed350bd5793ac6f7a58d6d2af15549b364f754fac2caea5eb7642b19', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjA3MWIwMGZmOTQwZDc2ZDhiNmI0NDY3NGMyNWUyYWUiLCJvZmZlcl9pZCI6Im1heF81OTExNCJ9'],
    'max_61159' => ['24b57f5986e20648df6cb5618147aa14358bbfcee8d93732d0118835fd16b250', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYThjMDU5NWYzN2Y4YjFiYzMxODYyNGJiNzJmNThjMjQiLCJvZmZlcl9pZCI6Im1heF82MTE1OSJ9'],
    'max_61591' => ['e0c53110895dc689e04de3d1dd335301d27704b6aaad9bc26432de12a83ea496', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzEzZTM5OTdjNzI1NTJmNTg1ZmQyOTkxYTAzOWM0YWMiLCJvZmZlcl9pZCI6Im1heF82MTU5MSJ9'],
    'max_61760' => ['839233b565472a7fb5bb89c6a13132aa033ebbdeb9a6242b40a760c6281a9f30', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMzg0OWFjNTc1N2JkMDk4ZTNkNmU5YWY4ZDliMThkYTkiLCJvZmZlcl9pZCI6Im1heF82MTc2MCJ9'],
    'max_63191' => ['7255137a96439018c6ee4abecfe16d79eeb24bd67e67349a5f8b5e90c598655e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTk0MTAzY2VlNTdhN2ViMDkzMGNkNjg5ZGZiM2ZkMmMiLCJvZmZlcl9pZCI6Im1heF82MzE5MSJ9'],
    'max_63674' => ['31f1142911cae7a9906a1388e220366bb633c3c8ef40eaad11a1fe9a06b43d42', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZWUwMDM5YzFlZGVlODY3MjljNTdjZmEyOWMxOTA5MDgiLCJvZmZlcl9pZCI6Im1heF82MzY3NCJ9'],
    'max_64914' => ['5cbcce72d394cbdf542e417caaf69ee5b76d7f0b94983a33816f5e39ed73ea54', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfM2I0MDBkMzJkZTZlNDg4NDc1ZTA5ZDgxMTUyZjdhM2EiLCJvZmZlcl9pZCI6Im1heF82NDkxNCJ9'],
    'max_64918' => ['5ce478bfdb4a5cf1f5e6e812cbd6f34e9dd533f6fc57cb705e941df4d5ba63f1', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZWQ5MDYyNzdjNjljOWNmMjNjNTNlMDA5M2JjNmZmOWEiLCJvZmZlcl9pZCI6Im1heF82NDkxOCJ9'],
    'max_65108' => ['19f03b19edf1e64f94d4cd3587ec27e5832d45e62658afa693b6debab814e0d5', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDZhYjk4ZmRmZTk1OTc0YzllNmIyYWMwZGFiYjI1ZTYiLCJvZmZlcl9pZCI6Im1heF82NTEwOCJ9'],
    'max_65164' => ['04551ac5c75375f4040a5d53bcee5e56dee6c7b5e63cf293cae4e60a020ec064', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjczNTFlZWVmODkxZDA4YWIwZTYyNDEwYzU0MTAxZmMiLCJvZmZlcl9pZCI6Im1heF82NTE2NCJ9'],
    'max_65712' => ['d71b42d863ad13ee4548709a460eb101a83da202fa64e8c7d926966927835a2a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDkwMDhiYmUyY2Q5ODNkODFhZGVlY2M5YjgzNWQ1MmMiLCJvZmZlcl9pZCI6Im1heF82NTcxMiJ9'],
    'max_65877' => ['fbf95ffa7a543e1c4f3db6a9d3c1e8ec6b0cbf01f348966ea675f0cce4d242ec', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTI1M2Q4YzEzOWRhZGY0YWE4NTc5N2UzYTUzMDFkZDIiLCJvZmZlcl9pZCI6Im1heF82NTg3NyJ9'],
    'max_66150' => ['0c3ebbf77374875c5fc6fb5563bcd8a4324d1fa5a6fe76682e6ac90505c5bf14', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTA0NTM2M2M2YTc5MDhlMDg5ZTc2YzA0NWIzNzM1ZTMiLCJvZmZlcl9pZCI6Im1heF82NjE1MCJ9'],
    'max_66547' => ['80e976c2cb299c53fcc4913ead4271d605dd6929a898b4156068732459cd85ff', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOWQ4NzIyOWE3YWQ0YWYxY2QzNmNlNzNjMjA3ZWRiM2EiLCJvZmZlcl9pZCI6Im1heF82NjU0NyJ9'],
    'max_66564' => ['c94ecf9f190bdf47299c4ab1ec27d3c54192d41722fff86f26c22baf927d180c', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMGUzNzdlMWE3ODU1ODI0NmE4YzlhOTdmZDRlZDNkYTAiLCJvZmZlcl9pZCI6Im1heF82NjU2NCJ9'],
    'max_68907' => ['e48a10e9a29d4b5468a897da03c9c1109c9e50fe946de1b9650b0605beb6c977', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzk5YjdjMjhiYWI3ZTdiZWIyNTYwZDA5MWMzZmNlNzkiLCJvZmZlcl9pZCI6Im1heF82ODkwNyJ9'],
    'max_69116' => ['c9e884c2d0b2d7e87081fce7ab5c0be25260a079bacf3c37a2fee0300f0318d1', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMDM0M2VkNzNhOTZhNjM5ZGZkZTQ2YTIxOTI1OGVmN2EiLCJvZmZlcl9pZCI6Im1heF82OTExNiJ9'],
    'max_69155' => ['7095ea0c67be774237301491cb0aef39d21bf012b9272bc00df434d22e0d5ec0', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfODcxNGQyOTc2YjI3OWRmODVjNmRjYjk2NTUyMTI3YjgiLCJvZmZlcl9pZCI6Im1heF82OTE1NSJ9'],
    'max_69260' => ['a9504ea88bbbd0df3fa44268a6606080aa527fdbf210d1201ee9635c4ada72d9', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjkxZjgzZWZjYzg3NjUyMzFhZWFjNDBlNzk4NDU4NGUiLCJvZmZlcl9pZCI6Im1heF82OTI2MCJ9'],
    'max_69409' => ['1bbdd8b40e9f428131b9e190e3d6c80d1e8d3a2b1395987b69f7b642e8f9cb37', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzg4ZTU0YjE3MTg5MzgyM2E0MDBlMzdkMDMxMmVjZmQiLCJvZmZlcl9pZCI6Im1heF82OTQwOSJ9'],
    'max_70030' => ['157ccdc31e4cb540aa90ef267d484a8c18f659c492fda0e4e60a9e5f08860b02', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYWFkNTI5Y2E1NWNlMDI2NDYwY2ZmY2ZhYWVjZDY0Y2UiLCJvZmZlcl9pZCI6Im1heF83MDAzMCJ9'],
    'max_73055' => ['6a63b8d41e20510bf49d1a3dd06354ea295cacdb18ceb83e1f3b15e560594699', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfODMwOGY1MDkzYTc4MzE0NmQ3MDQ5NWUzMjVhMTAwZTQiLCJvZmZlcl9pZCI6Im1heF83MzA1NSJ9'],
    'max_73082' => ['bd588b34df8c7dfd1df88fd496588bc3123d7c77e087ef0e577875750268fa5a', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMDI2Y2UxNjU0MGZkZTEyN2Q1N2U1NjMxMTFjNjc0MzEiLCJvZmZlcl9pZCI6Im1heF83MzA4MiJ9'],
    'max_73343' => ['73f34b0396d1e503c4b3e4f06b7f978dcc975699de8b183c761469806b5fe36f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMzM1Y2FlNGU5N2ExMDJmNTA0OGRkN2I0YjNmYmQ2OWUiLCJvZmZlcl9pZCI6Im1heF83MzM0MyJ9'],
    'max_73477' => ['fd8cc2becd91cd355de43256ee0fe3f61c67e11f47da18a53df2e67c57bdb965', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYmEwYWU4MDE1MzUyYjQ2Mzc5OTg3YzY0ZTU5YTRhMDAiLCJvZmZlcl9pZCI6Im1heF83MzQ3NyJ9'],
    'max_75100' => ['0a8ffeaaadf66afa601c58e0a2b8979ff0477f57503b67529fcb2ad8abdc80a9', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjM2MDJhZDYxNzAzODk0NGU0ODFkMjNiODZlNzI1ZjEiLCJvZmZlcl9pZCI6Im1heF83NTEwMCJ9'],
    'max_76318' => ['39ad1dc956509f3888473c3553bfc854482d5e81c47b8451d45064e8b19fc202', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzI2YmQ4Nzk4MWU2ZmM4MDJiZjUxZmIwZGYxYzVmNDciLCJvZmZlcl9pZCI6Im1heF83NjMxOCJ9'],
    'max_76588' => ['564cbea2bac1661147116b85bf31a59f8f938c571b846331e42eda77db82bcaf', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfY2UwZjE3NjQyYmViNGUzMGFiZjkzZTI3NTQ4MmE1NTciLCJvZmZlcl9pZCI6Im1heF83NjU4OCJ9'],
    'max_77914' => ['458306a2e4e1e04b50181f99273169f4e47290f5e8a4027d15f58adb07edde83', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZWE0OTEwNTVhMzEyYTUxNTE4MDU0NmFjZGUzOTI4ZGUiLCJvZmZlcl9pZCI6Im1heF83NzkxNCJ9'],
    'max_78898' => ['a082b725b3439a13f34ada8f5f0785d9b22c28015e83313c5ea4dfe8a7c9d4e3', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTUzMzVjZGQzNTZkZGQzMDQ0MGUyZjNhMmY5NjIzYzgiLCJvZmZlcl9pZCI6Im1heF83ODg5OCJ9'],
    'max_79059' => ['ce8ed322a349c238202ec14c4a54cffdb23249ab0d5bf4a22925b3601be822e7', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMDdkM2JkYWRhODNkNGJlYjBkYWYwZDljMzQ3N2UzYjQiLCJvZmZlcl9pZCI6Im1heF83OTA1OSJ9'],
    'max_79071' => ['61e3c0f6dcb15fe8facf72dca6828928470301d717fea0ef2a728f8535f6c0d5', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfY2JjODgwYmViODI4N2Q2NTg5M2EwZjY5NTNlMWQ4MzAiLCJvZmZlcl9pZCI6Im1heF83OTA3MSJ9'],
    'max_80713' => ['3ca8d347ef6e18b91a70803324bd6e219f8c284d7e166b0ae97f8e67629d8793', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTM5MTc3NWMyMTc4MzE1Y2ExZTU2MTdhZjVlN2I3ZDEiLCJvZmZlcl9pZCI6Im1heF84MDcxMyJ9'],
    'max_81173' => ['a9d610918c9cdda3ba5f5ff30fb95e4fd6675bf4b044ab8dbb531dbf42f080db', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDViMGRjZDk3NWU4MGFkMjdlYjM3YmYyNjUyNTJiOTQiLCJvZmZlcl9pZCI6Im1heF84MTE3MyJ9'],
    'max_82106' => ['69f8aba67f25d52a4590b22bfccae3ef696241c7005bf1b24aa61b5e58bc0dc6', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGI2YzE3OTNjYjAxNDFkMjQ5ZmUxMmFmNmMxMWM4NTciLCJvZmZlcl9pZCI6Im1heF84MjEwNiJ9'],
    'max_82504' => ['b939fdcd4d1979adcd48918816c15350b82fc75347a8f8e2c56098d3b2f960cc', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMTI5NDg5Y2M1Y2ZkOTBjZDE4YWQ1MmJhNDg3YWFhYzIiLCJvZmZlcl9pZCI6Im1heF84MjUwNCJ9'],
    'max_82716' => ['41e38604388acd42eead4341d5e1f4b8f79e9bbf07eb42576e5c1190386b6f19', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjZiNTEzOGY2M2VjNzcxZWM0N2UzYjA2Y2JjZTg2ZTYiLCJvZmZlcl9pZCI6Im1heF84MjcxNiJ9'],
    'max_83105' => ['8322333a5a1c2497d672c3f1db58f2316b1f062914aa3760400b9e9ba0359e82', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMjg1YzBlZWRjNDQyZDY3N2ViM2E5ZjZhNzZkNDM4NjUiLCJvZmZlcl9pZCI6Im1heF84MzEwNSJ9'],
    'max_85417' => ['ac5e2f2de548a6cf1e25058bb012132b692f2c8e38f5c7e9596bb9075c2a7e2d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTFkY2I1ODdkNjlkZDNlYTg3OWU2MTVjNDNjOWM2ZDQiLCJvZmZlcl9pZCI6Im1heF84NTQxNyJ9'],
    'max_91404' => ['e40ef0d972451778467c46a4faf049b7a983dadf0d1fd1270aadb02ed50f2121', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNWRhN2Q0ZTI3ZjA4NjM5N2M5ZjJhNTMwOTVkMTkzMDAiLCJvZmZlcl9pZCI6Im1heF85MTQwNCJ9'],
    'max_98723' => ['f4ea895a498abc1b6bca91993fd6cb3f6a1ec7c1a9d5788b45495e22d17c199d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDg2NGFiNWIxZTFiN2I5NzQxYjY1ODM2ZGViMjc4NGUiLCJvZmZlcl9pZCI6Im1heF85ODcyMyJ9'],
    'max_107938' => ['448d9d2b33f8abb14b22b02d44c2b709e73b65a825b94e22bb38b82523db7b81', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNTU4ZjNhZmIyMjJmYTE0NmZiMjUwMjZhYmQwOTE2OWEiLCJvZmZlcl9pZCI6Im1heF8xMDc5MzgifQ'],
    'max_107965' => ['7aea255f337e8903b49c97f6888e99b8ff4e35920d61331e2634ece9f67516d2', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDlhZWYwNjdhNmVjMjZjMWFiODM4Yjk3ZGY4YzBhODYiLCJvZmZlcl9pZCI6Im1heF8xMDc5NjUifQ'],
    'max_108090' => ['26d99de65010d9189c1b6f0e34fce4722f3118d0972e74163457df5887f72638', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYjBlNDAwYmQ4NGQ0YTIyMDg2MmI4MzdiMWQ5ZjAwYmQiLCJvZmZlcl9pZCI6Im1heF8xMDgwOTAifQ'],
    'max_109149' => ['3fbc29135094c9298e81df33e0fc9b8c616ec52210c54bdac8c3d289f5cff538', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNjNjNGM4NGFhNTc5YTY3MzhkM2VjYjQzN2RkNTA1ZTkiLCJvZmZlcl9pZCI6Im1heF8xMDkxNDkifQ'],
    'max_109900' => ['b920760ad4e05c392e0fdf29c07d073e758d9b2b244c0ef74e032aa21d79ac19', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYTA3NjA0NzhkZTJmZWYzNDg2MTNiOWQ1NDlkODZlMjAiLCJvZmZlcl9pZCI6Im1heF8xMDk5MDAifQ'],
    'max_111045' => ['2e63eb143dbde9315c06521feeace3c17b5673ef299387cee51991d7542aecc8', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOWFiNjY0N2JlNGM3MjdlN2FhZTRhNTgxYzkyZmRlZTIiLCJvZmZlcl9pZCI6Im1heF8xMTEwNDUifQ'],
    'max_111129' => ['6bc3cdd31b2469c18e9baf57622f9648d3d2cce6e2d984fd8beec57d55a8fadb', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfMmYwMTBhMzI1MzY5YzdlMzg3M2IzOGY2ZmU1YThjN2MiLCJvZmZlcl9pZCI6Im1heF8xMTExMjkifQ'],
    'max_111801' => ['815a04296c336e907d049ab0c1f7f3737606bfb1c8c4ddd35b570001da3acf3e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZmMzZjk0ZTc4YTQwYzMxZjExYjE5MWJkZDQ4NzJlMmEiLCJvZmZlcl9pZCI6Im1heF8xMTE4MDEifQ'],
    'max_112914' => ['9cd97d06ea1702c7872469977b1479d441c3dafe4cc880d5ef458a7b38a82159', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOTk1NzdiMTFmMzA0YTcxN2Q1NDVmNjk5YmFlMDk2Y2UiLCJvZmZlcl9pZCI6Im1heF8xMTI5MTQifQ'],
    'max_113292' => ['2d51a2f558402c38776e07875d81f19b93fac4256c2004b63253e8a896d7b394', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZDcyOGQ3NjdhMmVhZmM0ODk5MzM1NDJjYzk5NzMxZDUiLCJvZmZlcl9pZCI6Im1heF8xMTMyOTIifQ'],
    'max_115918' => ['f35a94c92471774adc22d96b19d8b34c5414e39797c2992319ceff6d65c3b13f', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNzFlZTJhZDZlYmIyM2RmYTUzYzNkMGZhYmI1YTRmNTgiLCJvZmZlcl9pZCI6Im1heF8xMTU5MTgifQ'],
    'max_119046' => ['0380c828485a74783deccfba54e9a06378351a41f31dd71e1c470ea33f13e709', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDMwNTg0YWFmMzUzNTU3NDY3YTIxYmQwZGQ1ZTMzYjgiLCJvZmZlcl9pZCI6Im1heF8xMTkwNDYifQ'],
    'max_120209' => ['16d6159a5521de52683f1a6b45d133dd7de7a783e26a11faf7f5199847b30629', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfOWRlMGVhYmQ0YTU4NjExYjcxNGNlZDBkMWZmY2UxMGEiLCJvZmZlcl9pZCI6Im1heF8xMjAyMDkifQ'],
    'max_126417' => ['c88e0f934dc941299af625b3147a0a62498d7562fbcecd6af84961893f9c2cce', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfNDg5ZTVmNTk3MGEyNzU2MzNlNWM3YjZiMzc2Y2NhODQiLCJvZmZlcl9pZCI6Im1heF8xMjY0MTcifQ'],
    'max_127988' => ['60fc8a536941e170da6b3eeab87517e40a7351caa71aa0bf9bd83351b6fdc81d', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGEyNmM5OTQxZDM2YjVlY2I3ODZiYjI0NWQwZDI0MzkiLCJvZmZlcl9pZCI6Im1heF8xMjc5ODgifQ'],
    'max_128087' => ['d53ef34823dbeed083da3c70cd596ccffa799cc22dc9723922a0b029592a6d7b', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYmQ5NTI3ZjY5YjFkMmFmZDY1NTQwYzRhNjc1MTJmOTUiLCJvZmZlcl9pZCI6Im1heF8xMjgwODcifQ'],
    'max_129161' => ['ed1a171db5f633930754be494727ee5a0dcad72b308e7789fd7947f16a8cd7b2', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjExNWVjNmIxNzM5NGYxODdhMThhZjE1ZDdkNWMyMDciLCJvZmZlcl9pZCI6Im1heF8xMjkxNjEifQ'],
    'max_129406' => ['3bf3a4d9c1c24d5be767ff7321c0e134386cdad1c8918a6aa3ca16b36ef04cea', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZjBiNTlmYmFkYjczMjRiNGY2YWExMzM2Nzg2ZjdiOTAiLCJvZmZlcl9pZCI6Im1heF8xMjk0MDYifQ'],
    'max_131884' => ['85bb9fdd261c5b0042de3624f55147fc97d18ba025aa514151f10f10f6ecabf1', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfY2JhMTk1YWUwMTBhZDZhMzIwNjI1NjVhYmQ2MGM2YzgiLCJvZmZlcl9pZCI6Im1heF8xMzE4ODQifQ'],
    'max_157359' => ['9630c2636db841e8580fb4866e709e965361a09d9deb099fea25bd72a3a1a59e', 'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfYzRlNjYwNzhiZDY2ODcxM2MyYmZhYjQ0ZGY5ZmNkMDAiLCJvZmZlcl9pZCI6Im1heF8xNTczNTkifQ'],
];

const ANYTOUR_MAIN_MAX = [
    'max_132' => '2482a1cfe5be0020739ff0380bf7f0d249097a170daed7589f8928065703bd5a',
    'max_174' => '22abc8977417fc002a01c8932f54387e7b6a81fd8eddf75fc7ef9e3f3e4c44a4',
    'max_218' => 'a5d844b3df3e923d746428c4d31b183219bd018d6610a911e675124e3bc2622f',
    'max_240' => 'ffadd267f62cd53b650083e90580c40a436fa0d7c5f513e512de2636d3c4037e',
    'max_245' => 'ac420bd48776149729b64a493886283fbd786641a0ad9a49b6f8491d145e00ee',
    'max_253' => 'ea47f0ec9800bf4e9dcc563efa405f4c0233b380431b0b35e468f6edc36f1365',
    'max_260' => 'd579427e2832abc12c9e2426f1dcdef5384cbcee8ca7c2ebefe16400ad1e98d4',
    'max_325' => '8868187b3a480935b2976632f166e51001f161cd6cf894aa94edf245717db64f',
    'max_341' => 'c584f3257bf1cf22f5b34f28faeac2758bd444b736107ccaf7a814a1e017d135',
    'max_415' => 'a2c718776753c3c6780eceb28e73deed367ddf33271485256e6bacd58cc25d97',
    'max_418' => 'f1e1d704ba7a97032c82bdcb6992545aa7c4b040a42124418565ce575009adcc',
    'max_469' => '219f70405ac82399e1a1fdcc9304e88e4ce1624ed58513dfd630469e73f75335',
    'max_547' => '8bb15ab914d4d1849e33e694836c3d8bf18c694c63c6384906fd1b2552e87dd1',
    'max_1042' => '89ab7b1355fd011a3e1c246cfb0b636ac337915897d54f0fc7b4d8d8466b1bfa',
    'max_1344' => '16e557578a0856cbe6ff962085aea60e5cfd4838f055395eef5933a309126210',
    'max_1422' => 'f2a73205d3655a4a2fac6f97c0695023d5e00d0abd0d8e0a25c1fd4d4f5b63f7',
    'max_2493' => '75f5f1bd866556ab5f5db7458fe5e519c10ce418c014b3cbf890b43dbecaafae',
    'max_3452' => 'c4be9a348e60688e0e284dde4c9a7b5e66b3c9887d84c8855331ad81d9ce32cf',
    'max_4079' => '404d4966fc58dc53df86ef8f58c2c0b7dda5b9618c90f4cbc50f25f24af317b0',
    'max_4181' => 'fc98e41d68208989689c2c3701ddb0e5e1559a1d7aacd5fa1b64b069b04ffdc2',
    'max_12107' => '016dd6af2f55c2bc9833970664521d8861fec0062150c22df1b5ad231789ad84',
    'max_12111' => 'd092001f7ff04607f8713ef57e8d394ba468268213fcd107abec65f585ac07cb',
    'max_12125' => '0061a241d7e2138a8aae09f6879f42e4b3e5f54e17e4d0af070b4e4af22ed095',
    'max_28581' => '688af2e0033e674f6757ae60776905a4c5301bae303aedcf8e6d507f32f65b12',
    'max_37668' => '4e7e255c172494a81b4eb505c77e2b7c436e14983931ae2103ce7f0192de758a',
    'max_43676' => '4e98b87024ef36a7308bf490df141efa5dda3fa905bff77a085b28dcec6464b7',
    'max_50869' => '2956762dec83f32176b85326e17933dba26354a84aa4d8495dd930017704fc5a',
    'max_64895' => '33ea6645365f74222728b0ae1483e1397d7af69cd2a38d5d0392e7eadf1becd6',
    'max_70048' => 'c7598e2ee23a6ccc17cbadb4115928a903f0bcf61f7f90f78a79f6cbed663bfb',
    'max_73974' => '46b7c5da086d29d333d8373f564d2698a09a2fbccee263cf5ba6b9fc6bb25c1f',
    'max_74503' => 'c3374c8c062350744ea9c86cf68df618417da092ddd68f58068fb9d92993ea4f',
    'max_82606' => '5013f8f9ce13c4c73d48a2c9f318e14d082fbf336bdb854fd5dab2455c2d7d29',
    'max_99713' => '0967da5d23c0af529c68034420d3898bba876f48487dda4f0dcd94958344f7fb',
    'max_132016' => 'dcf691c7b5fd5bede3e961b9834267cb506162d04706934e77f632373e6306f8',
];
// The reviewed big-post assignments in hotel-posts-telegram-main19.php.
// The two conditional routes with last-confirmed small-post targets are excluded.
const ANYTOUR_MAIN_TELEGRAM = [
    'tg_106' => ['468', '928'],
    'tg_109' => ['82', '819'],
    'tg_114' => ['469', '948'],
    'tg_125' => ['77', '852'],
    'tg_132' => ['78', '17'],
    'tg_133' => ['735', '867'],
    'tg_139' => ['140', '905'],
    'tg_140' => ['209', '949'],
    'tg_150' => ['71', '1034'],
    'tg_174' => ['67', '1792'],
    'tg_195' => ['617', '952'],
    'tg_206' => ['622', '963'],
    'tg_218' => ['673', '579'],
    'tg_231' => ['598', '969'],
    'tg_232' => ['55', '831'],
    'tg_236' => ['1110', '1074'],
    'tg_237' => ['46', '1021'],
    'tg_240' => ['22', '501'],
    'tg_246' => ['106', '970'],
    'tg_247' => ['206', '889'],
    'tg_260' => ['118', '192'],
    'tg_262' => ['50', '1080'],
    'tg_263' => ['90', '999'],
    'tg_266' => ['757', '1003'],
    'tg_272' => ['117', '894'],
    'tg_280' => ['59', '292'],
    'tg_287' => ['95', '964'],
    'tg_288' => ['471', '1128'],
    'tg_293' => ['83', '249'],
    'tg_302' => ['222', '972'],
    'tg_325' => ['599', '208'],
    'tg_352' => ['346', '540'],
    'tg_358' => ['65', '328'],
    'tg_371' => ['80', '1037'],
    'tg_393' => ['85', '1083'],
    'tg_408' => ['120', '997'],
    'tg_415' => ['472', '1754'],
    'tg_416' => ['42', '1051'],
    'tg_418' => ['566', '300'],
    'tg_435' => ['96', '906'],
    'tg_441' => ['121', '1001'],
    'tg_454' => ['62', '956'],
    'tg_456' => ['60', '476'],
    'tg_465' => ['116', '1052'],
    'tg_466' => ['473', '925'],
    'tg_469' => ['12', '19'],
    'tg_483' => ['575', '603'],
    'tg_497' => ['597', '1057'],
    'tg_513' => ['217', '908'],
    'tg_599' => ['839', '995'],
    'tg_632' => ['928', '955'],
    'tg_706' => ['853', '355'],
    'tg_713' => ['297', '731'],
    'tg_768' => ['855', '516'],
    'tg_932' => ['574', '1059'],
    'tg_948' => ['582', '1087'],
    'tg_954' => ['393', '1055'],
    'tg_955' => ['392', '1095'],
    'tg_961' => ['348', '971'],
    'tg_964' => ['259', '1110'],
    'tg_975' => ['254', '1131'],
    'tg_996' => ['325', '1063'],
    'tg_1013' => ['591', '920'],
    'tg_1014' => ['345', '1604'],
    'tg_1015' => ['368', '1526'],
    'tg_1026' => ['263', '676'],
    'tg_1032' => ['387', '1069'],
    'tg_1033' => ['212', '698'],
    'tg_1035' => ['185', '610'],
    'tg_1055' => ['419', '1090'],
    'tg_1067' => ['273', '1066'],
    'tg_1074' => ['189', '232'],
    'tg_1096' => ['302', '743'],
    'tg_1100' => ['173', '1072'],
    'tg_1105' => ['349', '1018'],
    'tg_1142' => ['343', '1081'],
    'tg_1143' => ['235', '738'],
    'tg_1149' => ['741', '890'],
    'tg_1151' => ['152', '1102'],
    'tg_1196' => ['440', '860'],
    'tg_1221' => ['238', '1078'],
    'tg_1246' => ['351', '885'],
    'tg_1257' => ['251', '865'],
    'tg_1258' => ['280', '418'],
    'tg_1260' => ['548', '288'],
    'tg_1273' => ['355', '1098'],
    'tg_1334' => ['169', '664'],
    'tg_1336' => ['453', '1032'],
    'tg_1344' => ['411', '82'],
    'tg_1354' => ['197', '453'],
    'tg_1362' => ['191', '950'],
    'tg_1402' => ['312', '1085'],
    'tg_1420' => ['540', '769'],
    'tg_1421' => ['552', '1076'],
    'tg_1429' => ['285', '1125'],
    'tg_1433' => ['350', '1314'],
    'tg_1439' => ['300', '954'],
    'tg_1451' => ['151', '702'],
    'tg_1456' => ['362', '919'],
    'tg_1569' => ['571', '674'],
    'tg_1649' => ['369', '882'],
    'tg_1702' => ['515', '953'],
    'tg_1716' => ['371', '1250'],
    'tg_1959' => ['470', '526'],
    'tg_1960' => ['203', '578'],
    'tg_1963' => ['64', '587'],
    'tg_1972' => ['391', '316'],
    'tg_2470' => ['658', '914'],
    'tg_2490' => ['685', '912'],
    'tg_2493' => ['661', '196'],
    'tg_2522' => ['1049', '1120'],
    'tg_2588' => ['689', '346'],
    'tg_2651' => ['424', '605'],
    'tg_2673' => ['425', '1534'],
    'tg_2794' => ['1056', '768'],
    'tg_3415' => ['258', '755'],
    'tg_3452' => ['220', '1148'],
    'tg_4060' => ['289', '916'],
    'tg_4091' => ['264', '1092'],
    'tg_4181' => ['555', '204'],
    'tg_4270' => ['857', '911'],
    'tg_8020' => ['899', '839'],
    'tg_8094' => ['905', '567'],
    'tg_11791' => ['1047', '560'],
    'tg_12107' => ['556', '809'],
    'tg_12111' => ['24', '23'],
    'tg_12112' => ['43', '1046'],
    'tg_12119' => ['52', '1039'],
    'tg_13872' => ['57', '842'],
    'tg_13873' => ['58', '774'],
    'tg_14140' => ['593', '909'],
    'tg_15693' => ['532', '224'],
    'tg_17595' => ['455', '862'],
    'tg_21475' => ['63', '445'],
    'tg_21695' => ['166', '727'],
    'tg_24909' => ['188', '372'],
    'tg_26044' => ['53', '1528'],
    'tg_26844' => ['1048', '799'],
    'tg_28326' => ['347', '967'],
    'tg_28448' => ['370', '1434'],
    'tg_28460' => ['743', '1570'],
    'tg_28512' => ['353', '1461'],
    'tg_28581' => ['326', '270'],
    'tg_32322' => ['682', '1603'],
    'tg_32575' => ['47', '596'],
    'tg_37668' => ['66', '402'],
    'tg_42647' => ['718', '957'],
    'tg_43676' => ['642', '414'],
    'tg_43689' => ['878', '884'],
    'tg_47025' => ['271', '901'],
    'tg_51238' => ['514', '431'],
    'tg_54605' => ['431', '892'],
    'tg_55828' => ['268', '1121'],
    'tg_56092' => ['99', '915'],
    'tg_57028' => ['76', '626'],
    'tg_59114' => ['619', '917'],
    'tg_63191' => ['674', '918'],
    'tg_63833' => ['422', '1093'],
    'tg_64895' => ['49', '993'],
    'tg_64914' => ['426', '938'],
    'tg_64918' => ['1046', '1020'],
    'tg_65877' => ['227', '646'],
    'tg_66150' => ['54', '1736'],
    'tg_70030' => ['517', '982'],
    'tg_70048' => ['523', '37'],
    'tg_73055' => ['510', '927'],
    'tg_73082' => ['1025', '588'],
    'tg_73974' => ['207', '455'],
    'tg_74503' => ['146', '474'],
    'tg_75100' => ['726', '1380'],
    'tg_77914' => ['45', '924'],
    'tg_78905' => ['354', '1510'],
    'tg_79071' => ['234', '846'],
    'tg_82106' => ['754', '983'],
    'tg_82606' => ['248', '48'],
    'tg_85417' => ['638', '737'],
    'tg_88750' => ['356', '926'],
    'tg_91404' => ['476', '913'],
    'tg_99713' => ['641', '483'],
    'tg_107938' => ['224', '783'],
    'tg_108146' => ['190', '937'],
    'tg_112914' => ['48', '876'],
];
const ANYTOUR_MAIN_XML_LIMIT = 4000000;

function anytourMainFeedHasFreshPrice(DOMElement $offer, DateTimeImmutable $now): bool
{
    $price = $offer->getElementsByTagName('price')->item(0)?->textContent ?? '';
    $picture = $offer->getElementsByTagName('picture')->item(0)?->textContent ?? '';
    if (preg_match('/\A[1-9][0-9]*(?:\.[0-9]{1,2})?\z/D', $price) !== 1
        || !str_starts_with($picture, 'https://') || filter_var($picture, FILTER_VALIDATE_URL) === false
    ) {
        return false;
    }

    $description = $offer->getElementsByTagName('description')->item(0)?->textContent ?? '';
    if (preg_match('/Цена найдена мониторингом\s+(\d{2}\.\d{2}\.\d{4}),\s*(\d{2}:\d{2})\s+МСК/u',
        $description, $match) !== 1
    ) {
        return false;
    }
    $stamp = $match[1].' '.$match[2];
    $observed = DateTimeImmutable::createFromFormat('!d.m.Y H:i', $stamp, new DateTimeZone('Europe/Moscow'));
    if ($observed === false || $observed->format('d.m.Y H:i') !== $stamp) {
        return false;
    }
    $age = $now->getTimestamp() - $observed->getTimestamp();
    return $age >= 0 && $age < 36 * 3600;
}

function anytourMainFeedProject(string $source, string $platform, DateTimeImmutable $now): string
{
    $admission = match ($platform) {
        'max' => ANYTOUR_MAIN_MAX + ANYTOUR_MAIN_MAX_NEW_ROUTES,
        'telegram' => ANYTOUR_MAIN_TELEGRAM,
        default => throw new InvalidArgumentException('Unsupported feed platform'),
    };
    $prefix = $platform === 'max' ? 'max' : 'tg';
    if ($source === '' || strlen($source) > ANYTOUR_MAIN_XML_LIMIT
        || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $source)
    ) {
        throw new RuntimeException('Invalid feed input');
    }

    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        if (!$document->loadXML($source, LIBXML_NONET) || $document->doctype !== null) {
            throw new RuntimeException('Invalid feed XML');
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    $xpath = new DOMXPath($document);
    $containers = $xpath->query('/yml_catalog/shop/offers');
    $offers = $xpath->query('/yml_catalog/shop/offers/offer');
    if ($containers->length !== 1 || $offers->length < 1
        || $offers->length !== $document->getElementsByTagName('offer')->length
    ) {
        throw new RuntimeException('Invalid feed structure');
    }

    $seen = [];
    foreach (iterator_to_array($offers) as $offer) {
        $id = $offer->getAttribute('id');
        $urlNodes = $xpath->query('./url', $offer);
        if (preg_match('/\A'.$prefix.'_[1-9][0-9]{0,11}\z/D', $id) !== 1 || isset($seen[$id]) || $urlNodes->length !== 1) {
            throw new RuntimeException('Invalid offer identity');
        }
        $seen[$id] = true;
        $url = $urlNodes->item(0);
        if (!isset($admission[$id]) || !anytourMainFeedHasFreshPrice($offer, $now)) {
            $offer->parentNode->removeChild($offer);
            continue;
        }
        if ($platform === 'max') {
            $newRoute = ANYTOUR_MAIN_MAX_NEW_ROUTES[$id] ?? null;
            $expected = $newRoute[0] ?? $admission[$id];
            if (!hash_equals($expected, hash('sha256', $url->textContent))) {
                $offer->parentNode->removeChild($offer);
            } elseif ($newRoute !== null) {
                $url->nodeValue = $newRoute[1];
            }
            continue;
        }
        [$smallMid, $bigMid] = $admission[$id];
        if (!in_array($url->textContent, ['https://t.me/any_toour/'.$smallMid, 'https://t.me/anytour/'.$bigMid], true)) {
            $offer->parentNode->removeChild($offer);
            continue;
        }
        // Use the existing tracked Mini App link. The verified resolver selects the big post.
        $url->nodeValue = 'https://t.me/Any_tour_bot?startapp={yclid}_'.$id;
    }
    $result = $document->saveXML();
    if ($result === false) {
        throw new RuntimeException('Cannot serialize feed');
    }
    return $result;
}

if (PHP_SAPI === 'cli') {
    return;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    return;
}
$platform = $_GET['platform'] ?? null;
if (!in_array($platform, ['max', 'telegram'], true)) {
    http_response_code(404);
    return;
}

try {
    $source = @file_get_contents(__DIR__.'/feed/hotel-posts-'.$platform.'.xml', false, null, 0,
        ANYTOUR_MAIN_XML_LIMIT + 1);
    if ($source === false) {
        throw new RuntimeException('Feed source unavailable');
    }
    $xml = anytourMainFeedProject($source, $platform, new DateTimeImmutable());
} catch (Throwable $error) {
    error_log('AnyTour main-channel feed: '.$error::class.' '.$error->getMessage());
    http_response_code(503);
    header('Cache-Control: no-store');
    return;
}
header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=60');
header('X-Content-Type-Options: nosniff');
if ($method === 'GET') {
    echo $xml;
}
