s/(        bool \$refresh = false\n    \): array \{\n        \$catalog = self::get_catalog\(\$target, \$refresh\);\n)/$1        \$GLOBALS['SESSION']->mod_interactivevideo_mutant = 1;\n/;
