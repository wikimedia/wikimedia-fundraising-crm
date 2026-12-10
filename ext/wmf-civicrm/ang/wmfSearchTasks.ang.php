<?php
// Provides the WMF SearchKit dialog tasks - Contribution gateway/settlement edits & the Batch validate/diagnose check.
return [
  'js' => [
    'ang/wmfSearchTasks.module.js',
    'ang/wmfSearchTasks/*.js',
  ],
  'partials' => [
    'ang/wmfSearchTasks',
  ],
  'requires' => ['crmSearchTasks'],
  'basePages' => [],
];
