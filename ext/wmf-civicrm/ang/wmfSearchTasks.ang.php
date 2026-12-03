<?php
// Provides the "Edit gateway identifiers" & "Edit settlement information" SearchKit tasks for Contribution.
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
