<?php
// The field list (web/js/field_complete.js), tested with node: tests/js/field_complete_test.js.
passthru('node ' . escapeshellarg(__DIR__ . '/../js/field_complete_test.js') . ' 2>&1', $rc);
exit($rc);
