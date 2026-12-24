# The email is saved with nothing held, after the activation it stands for has changed.
s/return contenttype_activation::exclusively\(\$this->component, (function \(\) use \(\$data\): string \{.*?\n        \})\) \?\?/return ($1)() ??/s
