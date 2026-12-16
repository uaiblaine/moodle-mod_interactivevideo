# S402_module_of_any_plugin.
BEGIN {
    $from = q~if ($module === null || !$component || !preg_match($owned, $module)) {~;
    $to = q~if ($module === null || !$component) {~;
}
s/\Q$from\E/$to/;
