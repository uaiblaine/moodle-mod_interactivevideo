# The session is given back only once the catalog was read.
s/^ *\\core\\session\\manager::write_close\(\);\n//m;
s/(        return \[\n            'catalog')/        \\core\\session\\manager::write_close();\n$1/
