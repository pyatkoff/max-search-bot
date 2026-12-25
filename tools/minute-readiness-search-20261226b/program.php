<?php declare(strict_types=1);

try { $out=[]; $out['classes']=is_file('config.php') && is_file('services/ManagerSentSelectionSnapshot.php') && is_file('services/ArchiveResearchSemanticExtractor.php'); echo json_encode($out, JSON_THROW_ON_ERROR); } catch(Throwable) {exit(2);}
