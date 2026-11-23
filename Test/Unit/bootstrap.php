<?php

declare(strict_types=1);

// Standalone bootstrap: the classes under test have no Magento dependencies, so the suite can run
// without a Magento installation (this is what the GitHub Actions workflow does).
require_once dirname(__DIR__, 2) . '/Model/PaymentStatusClassifier.php';
require_once dirname(__DIR__, 2) . '/Model/NotificationMatcher.php';
require_once dirname(__DIR__, 2) . '/Model/RunBudget.php';
