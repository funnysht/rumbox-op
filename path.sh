#!/bin/bash
# Скрипт для упаковки rumbox-op
OUTPUT="rumbox-op_code.txt"

find . -type f \( -name "*.php" -o -name "*.js" -o -name "*.css" -o -name "*.html" -o -name "*.sh" \) \
-not -path "*/.*" \
-exec sh -c 'echo "\n\n=== FILE: {} ==="; cat "{}";' \; > "$OUTPUT"

echo "Проект упакован в $OUTPUT"
