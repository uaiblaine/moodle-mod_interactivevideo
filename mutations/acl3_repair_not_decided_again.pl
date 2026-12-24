# A repair that waited for another one asks the license server again.
s/        \$status = self::get_activation_status\(\$component\);\n        if \(\$status\['active'\]\) \{\n            return \$status;\n        \}\n//
