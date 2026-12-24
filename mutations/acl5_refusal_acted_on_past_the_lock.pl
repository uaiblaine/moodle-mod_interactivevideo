# The license server's refusal is acted on after the lock it was asked under is given back.
s/\$done = contenttype_activation::exclusively\(\$component, fn\(\): bool => \$this->confirm\(\$component\)\);/\$done = \$this->confirm(\$component);/
