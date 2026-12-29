<?php
declare(strict_types=1);
/**
 * Accepted Telegram destination transfers. Original PRICE provider receipts
 * continue to identify their original posts.
 */
function monitor_hook_transferred_telegram_target(int $hotelId): ?array {
    static $targets = [
        106 => ['https://t.me/any_toour/468', 'https://t.me/anytour/928', 3734, 928],
        109 => ['https://t.me/any_toour/82', 'https://t.me/anytour/819', 3794, 819],
        111 => ['https://t.me/any_toour/134', 'https://t.me/anytour/1742', 4302, 1742],
        114 => ['https://t.me/any_toour/469', 'https://t.me/anytour/948', 3750, 948],
        125 => ['https://t.me/any_toour/77', 'https://t.me/anytour/852', 3795, 852],
        132 => ['https://t.me/any_toour/78', 'https://t.me/anytour/1793', 3576, 1793],
        133 => ['https://t.me/any_toour/735', 'https://t.me/anytour/867', 3796, 867],
        139 => ['https://t.me/any_toour/140', 'https://t.me/anytour/905', 3725, 905],
        140 => ['https://t.me/any_toour/209', 'https://t.me/anytour/949', 3751, 949],
        150 => ['https://t.me/any_toour/71', 'https://t.me/anytour/1034', 3771, 1034],
        195 => ['https://t.me/any_toour/617', 'https://t.me/anytour/952', 3752, 952],
        206 => ['https://t.me/any_toour/622', 'https://t.me/anytour/963', 3753, 963],
        218 => ['https://t.me/any_toour/673', 'https://t.me/anytour/579', 3673, 579],
        231 => ['https://t.me/any_toour/598', 'https://t.me/anytour/969', 3754, 969],
        232 => ['https://t.me/any_toour/55', 'https://t.me/anytour/831', 3872, 831],
        233 => ['https://t.me/any_toour/56', 'https://t.me/anytour/1099', 4284, 1099],
        237 => ['https://t.me/any_toour/46', 'https://t.me/anytour/1021', 3916, 1021],
        240 => ['https://t.me/any_toour/22', 'https://t.me/anytour/501', 3683, 501],
        241 => ['https://t.me/any_toour/21', 'https://t.me/anytour/968', 4294, 968],
        246 => ['https://t.me/any_toour/106', 'https://t.me/anytour/970', 3755, 970],
        247 => ['https://t.me/any_toour/206', 'https://t.me/anytour/889', 3797, 889],
        262 => ['https://t.me/any_toour/50', 'https://t.me/anytour/1080', 3904, 1080],
        264 => ['https://t.me/any_toour/103', 'https://t.me/anytour/1288', 4245, 1288],
        266 => ['https://t.me/any_toour/757', 'https://t.me/anytour/1003', 3757, 1003],
        267 => ['https://t.me/any_toour/109', 'https://t.me/anytour/1317', 4246, 1317],
        272 => ['https://t.me/any_toour/117', 'https://t.me/anytour/894', 3798, 894],
        278 => ['https://t.me/any_toour/105', 'https://t.me/anytour/1253', 4272, 1253],
        280 => ['https://t.me/any_toour/59', 'https://t.me/anytour/292', 3875, 292],
        287 => ['https://t.me/any_toour/95', 'https://t.me/anytour/964', 3799, 964],
        288 => ['https://t.me/any_toour/471', 'https://t.me/anytour/1128', 3772, 1128],
        293 => ['https://t.me/any_toour/83', 'https://t.me/anytour/249', 3713, 249],
        302 => ['https://t.me/any_toour/222', 'https://t.me/anytour/972', 3800, 972],
        310 => ['https://t.me/any_toour/11', 'https://t.me/anytour/1708', 4286, 1708],
        325 => ['https://t.me/any_toour/599', 'https://t.me/anytour/208', 3677, 208],
        352 => ['https://t.me/any_toour/346', 'https://t.me/anytour/540', 3681, 540],
        358 => ['https://t.me/any_toour/65', 'https://t.me/anytour/328', 3701, 328],
        371 => ['https://t.me/any_toour/80', 'https://t.me/anytour/1037', 3758, 1037],
        380 => ['https://t.me/any_toour/250', 'https://t.me/anytour/1572', 4279, 1572],
        381 => ['https://t.me/any_toour/13', 'https://t.me/anytour/1721', 4285, 1721],
        389 => ['https://t.me/any_toour/81', 'https://t.me/anytour/1105', 4268, 1105],
        393 => ['https://t.me/any_toour/85', 'https://t.me/anytour/1083', 3702, 1083],
        408 => ['https://t.me/any_toour/120', 'https://t.me/anytour/997', 3710, 997],
        416 => ['https://t.me/any_toour/42', 'https://t.me/anytour/1051', 3759, 1051],
        418 => ['https://t.me/any_toour/566', 'https://t.me/anytour/300', 3678, 300],
        435 => ['https://t.me/any_toour/96', 'https://t.me/anytour/906', 3726, 906],
        441 => ['https://t.me/any_toour/121', 'https://t.me/anytour/1001', 3801, 1001],
        454 => ['https://t.me/any_toour/62', 'https://t.me/anytour/956', 3784, 956],
        456 => ['https://t.me/any_toour/60', 'https://t.me/anytour/476', 3876, 476],
        462 => ['https://t.me/any_toour/195', 'https://t.me/anytour/1438', 4276, 1438],
        465 => ['https://t.me/any_toour/116', 'https://t.me/anytour/1052', 3760, 1052],
        466 => ['https://t.me/any_toour/473', 'https://t.me/anytour/925', 3736, 925],
        483 => ['https://t.me/any_toour/575', 'https://t.me/anytour/603', 3773, 603],
        497 => ['https://t.me/any_toour/597', 'https://t.me/anytour/1057', 3761, 1057],
        513 => ['https://t.me/any_toour/217', 'https://t.me/anytour/908', 3727, 908],
        599 => ['https://t.me/any_toour/839', 'https://t.me/anytour/995', 3802, 995],
        613 => ['https://t.me/any_toour/187', 'https://t.me/anytour/1709', 4267, 1709],
        632 => ['https://t.me/any_toour/928', 'https://t.me/anytour/955', 3803, 955],
        706 => ['https://t.me/any_toour/853', 'https://t.me/anytour/355', 3804, 355],
        713 => ['https://t.me/any_toour/297', 'https://t.me/anytour/731', 3774, 731],
        768 => ['https://t.me/any_toour/855', 'https://t.me/anytour/516', 3775, 516],
        932 => ['https://t.me/any_toour/574', 'https://t.me/anytour/1059', 3762, 1059],
        948 => ['https://t.me/any_toour/582', 'https://t.me/anytour/1087', 3763, 1087],
        949 => ['https://t.me/any_toour/438', 'https://t.me/anytour/1748', 4304, 1748],
        954 => ['https://t.me/any_toour/393', 'https://t.me/anytour/1055', 3805, 1055],
        955 => ['https://t.me/any_toour/392', 'https://t.me/anytour/1095', 3806, 1095],
        961 => ['https://t.me/any_toour/348', 'https://t.me/anytour/971', 3897, 971],
        964 => ['https://t.me/any_toour/259', 'https://t.me/anytour/1110', 3764, 1110],
        975 => ['https://t.me/any_toour/254', 'https://t.me/anytour/1131', 3765, 1131],
        996 => ['https://t.me/any_toour/325', 'https://t.me/anytour/1063', 3768, 1063],
        1013 => ['https://t.me/any_toour/591', 'https://t.me/anytour/920', 3766, 920],
        1014 => ['https://t.me/any_toour/345', 'https://t.me/anytour/1604', 3823, 1604],
        1015 => ['https://t.me/any_toour/368', 'https://t.me/anytour/1526', 3920, 1526],
        1026 => ['https://t.me/any_toour/263', 'https://t.me/anytour/676', 3922, 676],
        1032 => ['https://t.me/any_toour/387', 'https://t.me/anytour/1069', 3807, 1069],
        1033 => ['https://t.me/any_toour/212', 'https://t.me/anytour/698', 3888, 698],
        1035 => ['https://t.me/any_toour/185', 'https://t.me/anytour/610', 3785, 610],
        1055 => ['https://t.me/any_toour/419', 'https://t.me/anytour/1090', 3808, 1090],
        1067 => ['https://t.me/any_toour/273', 'https://t.me/anytour/1066', 3809, 1066],
        1074 => ['https://t.me/any_toour/189', 'https://t.me/anytour/232', 3676, 232],
        1096 => ['https://t.me/any_toour/302', 'https://t.me/anytour/743', 3885, 743],
        1100 => ['https://t.me/any_toour/173', 'https://t.me/anytour/1072', 3810, 1072],
        1105 => ['https://t.me/any_toour/349', 'https://t.me/anytour/1018', 3786, 1018],
        1142 => ['https://t.me/any_toour/343', 'https://t.me/anytour/1081', 3811, 1081],
        1143 => ['https://t.me/any_toour/235', 'https://t.me/anytour/738', 3889, 738],
        1149 => ['https://t.me/any_toour/741', 'https://t.me/anytour/890', 3887, 890],
        1151 => ['https://t.me/any_toour/152', 'https://t.me/anytour/1102', 3812, 1102],
        1196 => ['https://t.me/any_toour/440', 'https://t.me/anytour/860', 3891, 860],
        1221 => ['https://t.me/any_toour/238', 'https://t.me/anytour/1078', 3813, 1078],
        1246 => ['https://t.me/any_toour/351', 'https://t.me/anytour/885', 3892, 885],
        1257 => ['https://t.me/any_toour/251', 'https://t.me/anytour/865', 3886, 865],
        1258 => ['https://t.me/any_toour/280', 'https://t.me/anytour/418', 3893, 418],
        1260 => ['https://t.me/any_toour/548', 'https://t.me/anytour/288', 3703, 288],
        1273 => ['https://t.me/any_toour/355', 'https://t.me/anytour/1098', 3687, 1098],
        1313 => ['https://t.me/any_toour/329', 'https://t.me/anytour/1056', 4257, 1056],
        1334 => ['https://t.me/any_toour/169', 'https://t.me/anytour/664', 3814, 664],
        1336 => ['https://t.me/any_toour/453', 'https://t.me/anytour/1032', 3815, 1032],
        1354 => ['https://t.me/any_toour/197', 'https://t.me/anytour/453', 3894, 453],
        1362 => ['https://t.me/any_toour/191', 'https://t.me/anytour/950', 3909, 950],
        1402 => ['https://t.me/any_toour/312', 'https://t.me/anytour/1085', 3830, 1085],
        1420 => ['https://t.me/any_toour/540', 'https://t.me/anytour/769', 3890, 769],
        1421 => ['https://t.me/any_toour/552', 'https://t.me/anytour/1076', 3816, 1076],
        1429 => ['https://t.me/any_toour/285', 'https://t.me/anytour/1125', 3817, 1125],
        1433 => ['https://t.me/any_toour/350', 'https://t.me/anytour/1314', 3898, 1314],
        1439 => ['https://t.me/any_toour/300', 'https://t.me/anytour/954', 3688, 954],
        1451 => ['https://t.me/any_toour/151', 'https://t.me/anytour/702', 3787, 702],
        1456 => ['https://t.me/any_toour/362', 'https://t.me/anytour/919', 3895, 919],
        1494 => ['https://t.me/any_toour/361', 'https://t.me/anytour/647', 4159, 647],
        1569 => ['https://t.me/any_toour/571', 'https://t.me/anytour/674', 3884, 674],
        1588 => ['https://t.me/any_toour/257', 'https://t.me/anytour/1279', 4269, 1279],
        1649 => ['https://t.me/any_toour/369', 'https://t.me/anytour/882', 3919, 882],
        1659 => ['https://t.me/any_toour/165', 'https://t.me/anytour/1350', 4247, 1350],
        1702 => ['https://t.me/any_toour/515', 'https://t.me/anytour/953', 3910, 953],
        1715 => ['https://t.me/any_toour/170', 'https://t.me/anytour/1416', 4274, 1416],
        1716 => ['https://t.me/any_toour/371', 'https://t.me/anytour/1250', 3921, 1250],
        1959 => ['https://t.me/any_toour/470', 'https://t.me/anytour/526', 3831, 526],
        1960 => ['https://t.me/any_toour/203', 'https://t.me/anytour/578', 3788, 578],
        1963 => ['https://t.me/any_toour/64', 'https://t.me/anytour/587', 3901, 587],
        1972 => ['https://t.me/any_toour/391', 'https://t.me/anytour/316', 3715, 316],
        2015 => ['https://t.me/any_toour/261', 'https://t.me/anytour/1640', 4280, 1640],
        2435 => ['https://t.me/any_toour/710', 'https://t.me/anytour/1256', 4240, 1256],
        2436 => ['https://t.me/any_toour/670', 'https://t.me/anytour/1309', 4296, 1309],
        2457 => ['https://t.me/any_toour/719', 'https://t.me/anytour/1265', 4242, 1265],
        2470 => ['https://t.me/any_toour/658', 'https://t.me/anytour/914', 3728, 914],
        2490 => ['https://t.me/any_toour/685', 'https://t.me/anytour/912', 3877, 912],
        2493 => ['https://t.me/any_toour/661', 'https://t.me/anytour/1797', 3585, 1797],
        2514 => ['https://t.me/any_toour/429', 'https://t.me/anytour/1058', 3848, 1058],
        2588 => ['https://t.me/any_toour/689', 'https://t.me/anytour/346', 3716, 346],
        2651 => ['https://t.me/any_toour/424', 'https://t.me/anytour/605', 3925, 605],
        2673 => ['https://t.me/any_toour/425', 'https://t.me/anytour/1534', 3926, 1534],
        3405 => ['https://t.me/any_toour/158', 'https://t.me/anytour/1760', 74, 1760],
        3415 => ['https://t.me/any_toour/258', 'https://t.me/anytour/755', 3789, 755],
        4060 => ['https://t.me/any_toour/289', 'https://t.me/anytour/916', 3820, 916],
        4074 => ['https://t.me/any_toour/497', 'https://t.me/anytour/1724', 4283, 1724],
        4091 => ['https://t.me/any_toour/264', 'https://t.me/anytour/1092', 3769, 1092],
        4181 => ['https://t.me/any_toour/555', 'https://t.me/anytour/1798', 3588, 1798],
        4270 => ['https://t.me/any_toour/857', 'https://t.me/anytour/911', 3790, 911],
        4432 => ['https://t.me/any_toour/247', 'https://t.me/anytour/1503', 4278, 1503],
        8020 => ['https://t.me/any_toour/899', 'https://t.me/anytour/839', 3821, 839],
        8094 => ['https://t.me/any_toour/905', 'https://t.me/anytour/567', 3870, 567],
        12112 => ['https://t.me/any_toour/43', 'https://t.me/anytour/1046', 3685, 1046],
        12117 => ['https://t.me/any_toour/51', 'https://t.me/anytour/1280', 4244, 1280],
        12119 => ['https://t.me/any_toour/52', 'https://t.me/anytour/1039', 3905, 1039],
        13869 => ['https://t.me/any_toour/108', 'https://t.me/anytour/1307', 4271, 1307],
        13872 => ['https://t.me/any_toour/57', 'https://t.me/anytour/842', 3873, 842],
        13873 => ['https://t.me/any_toour/58', 'https://t.me/anytour/774', 3874, 774],
        14140 => ['https://t.me/any_toour/593', 'https://t.me/anytour/909', 3829, 909],
        17595 => ['https://t.me/any_toour/455', 'https://t.me/anytour/862', 3700, 862],
        21475 => ['https://t.me/any_toour/63', 'https://t.me/anytour/445', 3900, 445],
        24909 => ['https://t.me/any_toour/188', 'https://t.me/anytour/372', 3717, 372],
        26044 => ['https://t.me/any_toour/53', 'https://t.me/anytour/1528', 3906, 1528],
        27652 => ['https://t.me/any_toour/315', 'https://t.me/anytour/1141', 4781, 1141],
        28272 => ['https://t.me/any_toour/683', 'https://t.me/anytour/1642', 4264, 1642],
        28326 => ['https://t.me/any_toour/347', 'https://t.me/anytour/967', 3896, 967],
        28448 => ['https://t.me/any_toour/370', 'https://t.me/anytour/1434', 3917, 1434],
        28460 => ['https://t.me/any_toour/743', 'https://t.me/anytour/1570', 3778, 1570],
        28509 => ['https://t.me/any_toour/485', 'https://t.me/anytour/1077', 4254, 1077],
        28512 => ['https://t.me/any_toour/353', 'https://t.me/anytour/1461', 3927, 1461],
        28581 => ['https://t.me/any_toour/326', 'https://t.me/anytour/270', 3679, 270],
        28668 => ['https://t.me/any_toour/167', 'https://t.me/anytour/1405', 4273, 1405],
        32322 => ['https://t.me/any_toour/682', 'https://t.me/anytour/1603', 3822, 1603],
        32342 => ['https://t.me/any_toour/239', 'https://t.me/anytour/1747', 4303, 1747],
        32575 => ['https://t.me/any_toour/47', 'https://t.me/anytour/596', 3902, 596],
        42647 => ['https://t.me/any_toour/718', 'https://t.me/anytour/957', 3878, 957],
        43676 => ['https://t.me/any_toour/642', 'https://t.me/anytour/1800', 3592, 1800],
        43689 => ['https://t.me/any_toour/878', 'https://t.me/anytour/884', 3723, 884],
        47025 => ['https://t.me/any_toour/271', 'https://t.me/anytour/901', 3724, 901],
        50261 => ['https://t.me/any_toour/713', 'https://t.me/anytour/1725', 4255, 1725],
        51238 => ['https://t.me/any_toour/514', 'https://t.me/anytour/431', 3791, 431],
        54605 => ['https://t.me/any_toour/431', 'https://t.me/anytour/892', 3779, 892],
        54914 => ['https://t.me/any_toour/879', 'https://t.me/anytour/1706', 4256, 1706],
        55511 => ['https://t.me/any_toour/579', 'https://t.me/anytour/1641', 4265, 1641],
        55828 => ['https://t.me/any_toour/268', 'https://t.me/anytour/1121', 3923, 1121],
        56092 => ['https://t.me/any_toour/99', 'https://t.me/anytour/915', 3729, 915],
        57028 => ['https://t.me/any_toour/76', 'https://t.me/anytour/626', 3719, 626],
        57066 => ['https://t.me/any_toour/260', 'https://t.me/anytour/1583', 4295, 1583],
        57217 => ['https://t.me/any_toour/246', 'https://t.me/anytour/1494', 4277, 1494],
        59114 => ['https://t.me/any_toour/619', 'https://t.me/anytour/917', 3730, 917],
        61760 => ['https://t.me/any_toour/373', 'https://t.me/anytour/1714', 4306, 1714],
        63191 => ['https://t.me/any_toour/674', 'https://t.me/anytour/918', 3731, 918],
        63833 => ['https://t.me/any_toour/422', 'https://t.me/anytour/1093', 3924, 1093],
        64914 => ['https://t.me/any_toour/426', 'https://t.me/anytour/938', 3780, 938],
        65020 => ['https://t.me/any_toour/292', 'https://t.me/anytour/1734', 4301, 1734],
        65164 => ['https://t.me/any_toour/875', 'https://t.me/anytour/1691', 4266, 1691],
        65877 => ['https://t.me/any_toour/227', 'https://t.me/anytour/646', 3720, 646],
        66150 => ['https://t.me/any_toour/54', 'https://t.me/anytour/1736', 3907, 1736],
        68984 => ['https://t.me/any_toour/192', 'https://t.me/anytour/1426', 4275, 1426],
        70030 => ['https://t.me/any_toour/517', 'https://t.me/anytour/982', 3686, 982],
        70048 => ['https://t.me/any_toour/523', 'https://t.me/anytour/1795', 3581, 1795],
        73055 => ['https://t.me/any_toour/510', 'https://t.me/anytour/927', 3690, 927],
        73342 => ['https://t.me/any_toour/104', 'https://t.me/anytour/1295', 4270, 1295],
        73974 => ['https://t.me/any_toour/207', 'https://t.me/anytour/1801', 3594, 1801],
        75100 => ['https://t.me/any_toour/726', 'https://t.me/anytour/1380', 3770, 1380],
        77914 => ['https://t.me/any_toour/45', 'https://t.me/anytour/924', 3733, 924],
        78905 => ['https://t.me/any_toour/354', 'https://t.me/anytour/1510', 3899, 1510],
        79071 => ['https://t.me/any_toour/234', 'https://t.me/anytour/846', 3792, 846],
        82106 => ['https://t.me/any_toour/754', 'https://t.me/anytour/983', 3781, 983],
        85417 => ['https://t.me/any_toour/638', 'https://t.me/anytour/737', 3793, 737],
        88750 => ['https://t.me/any_toour/356', 'https://t.me/anytour/926', 3918, 926],
        91404 => ['https://t.me/any_toour/476', 'https://t.me/anytour/913', 3689, 913],
        95159 => ['https://t.me/any_toour/294', 'https://t.me/anytour/1735', 4281, 1735],
        107938 => ['https://t.me/any_toour/224', 'https://t.me/anytour/783', 3782, 783],
        108146 => ['https://t.me/any_toour/190', 'https://t.me/anytour/937', 3908, 937],
        112914 => ['https://t.me/any_toour/48', 'https://t.me/anytour/876', 3903, 876],
        118475 => ['https://t.me/any_toour/194', 'https://t.me/anytour/1780', 447, 1780],
    ];
    return $targets[$hotelId] ?? null;
}

function monitor_hook_check_transferred_telegram_target(?array $publication, int $hotelId, array $target): void {
    [, $url, $publicationId, $mid] = $target;
    monitor_price_require(($publication['state'] ?? null) === 'sent'
        && (int)($publication['publication_id'] ?? 0) === $publicationId
        && ($publication['project_key'] ?? null) === 'anytour'
        && ($publication['platform'] ?? null) === 'telegram'
        && (string)($publication['channel_id'] ?? '') === '-1001845835645'
        && (string)($publication['external_message_id'] ?? '') === (string)$mid
        && ($publication['snapshot']['post_url'] ?? null) === $url
        && (int)($publication['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $hotelId,
        'hook_transferred_telegram_publication_changed');
}

function monitor_hook_legacy_telegram_redirect(int $hotelId): ?array {
    $redirects = [
        174 => ['https://t.me/any_toour/67', 'https://t.me/anytour/1792'],
        12107 => ['https://t.me/any_toour/556', 'https://t.me/anytour/809'],
        132 => ['https://t.me/any_toour/78', 'https://t.me/anytour/17'],
        469 => ['https://t.me/any_toour/12', 'https://t.me/anytour/19'],
        12111 => ['https://t.me/any_toour/24', 'https://t.me/anytour/23'],
        70048 => ['https://t.me/any_toour/523', 'https://t.me/anytour/37'],
        82606 => ['https://t.me/any_toour/248', 'https://t.me/anytour/48'],
        1344 => ['https://t.me/any_toour/411', 'https://t.me/anytour/82'],
        260 => ['https://t.me/any_toour/118', 'https://t.me/anytour/192'],
        415 => ['https://t.me/any_toour/472', 'https://t.me/anytour/1754'],
        2493 => ['https://t.me/any_toour/661', 'https://t.me/anytour/196'],
        3452 => ['https://t.me/any_toour/220', 'https://t.me/anytour/1148'],
        4181 => ['https://t.me/any_toour/555', 'https://t.me/anytour/204'],
        37668 => ['https://t.me/any_toour/66', 'https://t.me/anytour/402'],
        43676 => ['https://t.me/any_toour/642', 'https://t.me/anytour/414'],
        64895 => ['https://t.me/any_toour/49', 'https://t.me/anytour/993'],
        73974 => ['https://t.me/any_toour/207', 'https://t.me/anytour/455'],
        74503 => ['https://t.me/any_toour/146', 'https://t.me/anytour/474'],
        99713 => ['https://t.me/any_toour/641', 'https://t.me/anytour/483'],
        2458 => ['https://t.me/any_toour/686', 'https://t.me/anytour/1272'],
    ];
    return $redirects[$hotelId] ?? null;
}

function monitor_hook_telegram_redirect(int $hotelId): ?array {
    $target = monitor_hook_transferred_telegram_target($hotelId);
    return $target === null ? monitor_hook_legacy_telegram_redirect($hotelId) : [$target[0], $target[1]];
}

/** Keep the receipt's native post and substitute the destination of its existing ad offer. */
function monitor_hook_apply_telegram_redirect(array $row): array {
    $hotelId = $row['tourvisor_hotel_id'];
    $redirect = monitor_hook_telegram_redirect($hotelId);
    if ($redirect === null) {
        return $row;
    }
    [$oldUrl, $newUrl] = $redirect;
    monitor_price_require(($row['posts']['telegram'] ?? null) === $oldUrl
        && ($row['feed_binding']['posts']['telegram'] ?? null) === $oldUrl
        && ($row['feed_binding']['offer_ids']['telegram'] ?? null) === 'tg_'.$hotelId
        && ($row['feed_binding']['destinations']['telegram'] ?? null) === $oldUrl,
        'hook_telegram_redirect_source_changed');
    $row['feed_binding']['destinations']['telegram'] = $newUrl;
    return $row;
}

/** Read the selected offer only when there is exactly one matching offer and URL. */
function monitor_hook_telegram_offer_url(string $xml, string $offerId): ?string {
    if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
        return null;
    }
    $doc = new DOMDocument();
    $prior = libxml_use_internal_errors(true);
    try {
        $valid = $doc->loadXML($xml, LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($prior);
    }
    if (!$valid || $doc->documentElement?->tagName !== 'yml_catalog') {
        return null;
    }
    $match = null;
    foreach ($doc->getElementsByTagName('offer') as $offer) {
        if ($offer->getAttribute('id') === $offerId) {
            if ($match !== null) {
                return null;
            }
            $match = $offer;
        }
    }
    $urls = $match?->getElementsByTagName('url');
    return $urls !== null && $urls->length === 1 ? $urls->item(0)->textContent : null;
}

/** A collector release can continue to price the old destination until both feeds switch. */
function monitor_hook_select_telegram_redirect(array $row, ?string $telegramUrl, ?string $combinedUrl): array {
    $next = monitor_hook_apply_telegram_redirect($row);
    $oldUrl = $row['feed_binding']['destinations']['telegram'];
    $newUrl = $next['feed_binding']['destinations']['telegram'];
    monitor_price_require($telegramUrl === $combinedUrl && ($telegramUrl === $oldUrl || $telegramUrl === $newUrl),
        'hook_telegram_redirect_feed_not_ready');
    return $telegramUrl === $oldUrl ? $row : $next;
}

/** Admit the old destination only when checking an existing completed caption receipt. */
function monitor_hook_receipt_feed_binding_matches(mixed $previous, array $row): bool {
    $binding = $row['feed_binding'];
    if ($previous === $binding) {
        return true;
    }
    $redirect = monitor_hook_telegram_redirect($row['tourvisor_hotel_id']);
    $current = $binding['destinations']['telegram'] ?? null;
    if ($redirect === null || !in_array($current, $redirect, true)
        || ($binding['offer_ids']['telegram'] ?? null) !== 'tg_'.$row['tourvisor_hotel_id']
        || ($binding['posts']['telegram'] ?? null) !== $redirect[0]) {
        return false;
    }
    $accepted = $redirect;
    $legacy = monitor_hook_legacy_telegram_redirect($row['tourvisor_hotel_id']);
    if ($legacy !== null && $legacy[0] === $redirect[0]) {
        $accepted[] = $legacy[1];
    }
    foreach (array_unique($accepted) as $destination) {
        $binding['destinations']['telegram'] = $destination;
        if ($previous === $binding) {
            return true;
        }
    }
    return false;
}

/** Adapt only the receipt copy. Use the original caption and identity checks unchanged. */
function monitor_hook_telegram_caption_allowed(array $publication, array $row, string $platform, ?array $prior): bool {
    if ($prior !== null && monitor_hook_receipt_feed_binding_matches($prior['feed_binding'] ?? null, $row)) {
        $prior['feed_binding'] = $row['feed_binding'];
    }
    if($prior!==null && isset($prior['telegram_reselection'])){
        return $platform==='telegram' && monitor_price_reselection_current_caption($publication,$row,$prior);
    }
    return monitor_hook_caption_allowed($publication, $row, $platform, $prior);
}

