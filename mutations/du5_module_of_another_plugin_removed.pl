# DU5_module_of_another_plugin_removed: the module is removed though it is another plugin's.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            'module' => $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST),
            'instance' => 0,
~;
    $to = q~            'instance' => 0,
~;
}
s/\Q$from\E/$to/;
