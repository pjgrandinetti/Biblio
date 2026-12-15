<?php
/**
 * BibTeX Manager API
 * 
 * Single PHP file handling all server-side operations via JSON API.
 * Endpoints: list, save, delete, import, download
 * Read-only endpoints (no session lock): find, status, diff, export_subset, changelog,
 *   validate_entry, validate_bibtex
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

// Configuration
define('BIB_FILE', __DIR__ . '/refs.bib');
define('BACKUP_FILE', __DIR__ . '/refs.bib.bak');
define('SESSION_LOCK_FILE', __DIR__ . '/.session_lock');
define('SESSION_LOCK_TIMEOUT', 5 * 60); // 5 minutes in seconds
define('CHANGELOG_FILE', __DIR__ . '/.changelog.jsonl');
define('API_TOKEN_FILE', __DIR__ . '/.api_token');
define('READ_ONLY_ACTIONS', ['find', 'status', 'diff', 'export_subset', 'changelog', 'validate_entry', 'validate_bibtex']);

/**
 * BibTeX Parser Class
 */
class BibTeXParser {
    
    /**
     * Parse a BibTeX string into an array of entries
     */
    public static function parse(string $bibtex): array {
        $entries = [];
        $strings = [];
        
        // First, extract @string definitions
        preg_match_all('/@string\s*\{\s*(\w+)\s*=\s*["{]([^"}]+)["}]\s*\}/i', $bibtex, $stringMatches, PREG_SET_ORDER);
        foreach ($stringMatches as $match) {
            $strings[strtolower($match[1])] = $match[2];
        }
        
        // Match all entries: @type{key, ... }
        // Use a more robust approach to handle nested braces
        $pattern = '/@(\w+)\s*\{\s*([^,\s]+)\s*,/i';
        preg_match_all($pattern, $bibtex, $matches, PREG_OFFSET_CAPTURE);
        
        for ($i = 0; $i < count($matches[0]); $i++) {
            $type = strtolower($matches[1][$i][0]);
            $citekey = trim($matches[2][$i][0]);
            $startPos = $matches[0][$i][1];
            
            // Skip @string, @preamble, @comment
            if (in_array($type, ['string', 'preamble', 'comment'])) {
                continue;
            }
            
            // Find the matching closing brace
            $braceStart = strpos($bibtex, '{', $startPos);
            $content = self::extractBracedContent($bibtex, $braceStart);
            
            if ($content === null) {
                continue;
            }
            
            // Parse fields from content (skip the citekey part)
            $fieldsStart = strpos($content, ',');
            if ($fieldsStart === false) {
                continue;
            }
            
            $fieldsStr = substr($content, $fieldsStart + 1);
            $fields = self::parseFields($fieldsStr, $strings);
            
            $entries[] = [
                'type' => $type,
                'citekey' => $citekey,
                'fields' => $fields
            ];
        }
        
        return $entries;
    }
    
    /**
     * Extract content within matching braces
     */
    private static function extractBracedContent(string $str, int $start): ?string {
        if ($str[$start] !== '{') {
            return null;
        }
        
        $depth = 0;
        $len = strlen($str);
        
        for ($i = $start; $i < $len; $i++) {
            $char = $str[$i];
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($str, $start + 1, $i - $start - 1);
                }
            }
        }
        
        return null;
    }
    
    /**
     * Parse fields from the entry content
     * Properly handles = signs inside braced/quoted values
     */
    private static function parseFields(string $fieldsStr, array $strings): array {
        $fields = [];
        $len = strlen($fieldsStr);
        $i = 0;
        
        while ($i < $len) {
            // Skip whitespace and commas
            while ($i < $len && (ctype_space($fieldsStr[$i]) || $fieldsStr[$i] === ',')) {
                $i++;
            }
            if ($i >= $len) break;
            
            // Match field name (word characters)
            $fieldStart = $i;
            while ($i < $len && (ctype_alnum($fieldsStr[$i]) || $fieldsStr[$i] === '-' || $fieldsStr[$i] === '_')) {
                $i++;
            }
            if ($i === $fieldStart) {
                // No field name found, skip character
                $i++;
                continue;
            }
            $fieldName = strtolower(substr($fieldsStr, $fieldStart, $i - $fieldStart));
            
            // Skip whitespace
            while ($i < $len && ctype_space($fieldsStr[$i])) {
                $i++;
            }
            
            // Expect '='
            if ($i >= $len || $fieldsStr[$i] !== '=') {
                // Not a valid field assignment, skip
                continue;
            }
            $i++; // Skip '='
            
            // Skip whitespace
            while ($i < $len && ctype_space($fieldsStr[$i])) {
                $i++;
            }
            
            // Parse value - track braces and quotes properly
            $valueStart = $i;
            $braceDepth = 0;
            $inQuotes = false;
            
            while ($i < $len) {
                $char = $fieldsStr[$i];
                
                if ($char === '"' && $braceDepth === 0) {
                    $inQuotes = !$inQuotes;
                } elseif ($char === '{' && !$inQuotes) {
                    $braceDepth++;
                } elseif ($char === '}' && !$inQuotes) {
                    $braceDepth--;
                    if ($braceDepth < 0) $braceDepth = 0; // Safety
                } elseif ($char === ',' && $braceDepth === 0 && !$inQuotes) {
                    // End of this field's value
                    break;
                }
                $i++;
            }
            
            $valueStr = trim(substr($fieldsStr, $valueStart, $i - $valueStart));
            
            // Remove trailing comma if present (shouldn't be, but safety)
            $valueStr = rtrim($valueStr, ", \t\n\r");
            
            // Parse the value
            $value = self::parseValue($valueStr, $strings);
            
            if ($value !== '') {
                $fields[$fieldName] = $value;
            }
        }
        
        return $fields;
    }
    
    /**
     * Parse a field value (handles quotes, braces, concatenation, @string refs)
     */
    private static function parseValue(string $valueStr, array $strings): string {
        $parts = [];
        $current = '';
        $inQuotes = false;
        $braceDepth = 0;
        $len = strlen($valueStr);
        
        for ($i = 0; $i < $len; $i++) {
            $char = $valueStr[$i];
            
            if ($char === '"' && $braceDepth === 0) {
                if ($inQuotes) {
                    $parts[] = $current;
                    $current = '';
                }
                $inQuotes = !$inQuotes;
            } elseif ($char === '{' && !$inQuotes) {
                if ($braceDepth === 0) {
                    // Starting a braced value
                    $braceDepth++;
                } else {
                    $current .= $char;
                    $braceDepth++;
                }
            } elseif ($char === '}' && !$inQuotes) {
                $braceDepth--;
                if ($braceDepth === 0) {
                    $parts[] = $current;
                    $current = '';
                } else {
                    $current .= $char;
                }
            } elseif ($char === '#' && !$inQuotes && $braceDepth === 0) {
                // Concatenation - save current bare word if any
                $bareWord = trim($current);
                if ($bareWord !== '') {
                    // Check if it's a @string reference or number
                    if (isset($strings[strtolower($bareWord)])) {
                        $parts[] = $strings[strtolower($bareWord)];
                    } elseif (is_numeric($bareWord)) {
                        $parts[] = $bareWord;
                    } else {
                        $parts[] = $bareWord;
                    }
                }
                $current = '';
            } elseif ($inQuotes || $braceDepth > 0) {
                $current .= $char;
            } else {
                $current .= $char;
            }
        }
        
        // Handle any remaining bare word
        $bareWord = trim($current);
        if ($bareWord !== '' && !$inQuotes && $braceDepth === 0) {
            if (isset($strings[strtolower($bareWord)])) {
                $parts[] = $strings[strtolower($bareWord)];
            } elseif (is_numeric($bareWord)) {
                $parts[] = $bareWord;
            } else {
                $parts[] = $bareWord;
            }
        }
        
        return implode('', $parts);
    }
    
    /**
     * Format entries back to BibTeX string
     */
    public static function format(array $entries): string {
        $output = '';
        
        // Standard field order for consistent formatting
        $fieldOrder = [
            'author', 'title', 'journal', 'booktitle', 'publisher', 'school',
            'year', 'month', 'volume', 'number', 'pages', 'article-number',
            'doi', 'issn', 'isbn', 'url', 'eprint', 'archiveprefix', 'primaryclass',
            'howpublished', 'edition', 'editor', 'series', 'address', 'note', 'abstract'
        ];
        
        foreach ($entries as $entry) {
            $output .= "@{$entry['type']}{{$entry['citekey']},\n";
            
            // Sort fields according to standard order
            $sortedFields = [];
            foreach ($fieldOrder as $field) {
                if (isset($entry['fields'][$field])) {
                    $sortedFields[$field] = $entry['fields'][$field];
                }
            }
            // Add any remaining fields not in the standard order
            foreach ($entry['fields'] as $field => $value) {
                if (!isset($sortedFields[$field])) {
                    $sortedFields[$field] = $value;
                }
            }
            
            $fieldStrings = [];
            foreach ($sortedFields as $field => $value) {
                // Escape and format value
                $formattedValue = self::formatFieldValue($value);
                $fieldStrings[] = "  {$field} = {{$formattedValue}}";
            }
            
            $output .= implode(",\n", $fieldStrings);
            $output .= "\n}\n\n";
        }
        
        return $output;
    }
    
    /**
     * Format a field value for output
     */
    private static function formatFieldValue(string $value): string {
        // The value is already stored without outer braces/quotes
        // Just return as-is, the braces will be added by format()
        return $value;
    }
}

/**
 * RIS Parser Class
 * Converts RIS format to BibTeX for publishers that don't provide BibTeX
 */
class RisParser {
    
    /**
     * Parse RIS string and convert to BibTeX format
     * @param string $ris - The RIS content
     * @return string|null - BibTeX string or null if parsing fails
     */
    public static function toBibtex(string $ris): ?string {
        $lines = preg_split('/\r?\n/', $ris);
        $fields = [];
        $currentTag = null;
        $currentValue = '';
        
        foreach ($lines as $line) {
            // RIS lines are formatted as: TAG  - Value
            if (preg_match('/^([A-Z][A-Z0-9])\s+-\s*(.*)$/', $line, $matches)) {
                // Save previous tag if exists
                if ($currentTag !== null) {
                    if (!isset($fields[$currentTag])) {
                        $fields[$currentTag] = [];
                    }
                    $fields[$currentTag][] = trim($currentValue);
                }
                $currentTag = $matches[1];
                $currentValue = $matches[2];
            } elseif ($currentTag !== null && trim($line) !== '') {
                // Continuation line
                $currentValue .= ' ' . trim($line);
            }
        }
        
        // Save last tag
        if ($currentTag !== null) {
            if (!isset($fields[$currentTag])) {
                $fields[$currentTag] = [];
            }
            $fields[$currentTag][] = trim($currentValue);
        }
        
        if (empty($fields)) {
            return null;
        }
        
        // Map RIS type to BibTeX type
        $typeMap = [
            'JOUR' => 'article',
            'BOOK' => 'book',
            'CHAP' => 'incollection',
            'CONF' => 'inproceedings',
            'THES' => 'phdthesis',
            'RPRT' => 'techreport',
            'MGZN' => 'article',
            'NEWS' => 'article',
            'ELEC' => 'misc',
            'GEN' => 'misc'
        ];
        
        $risType = $fields['TY'][0] ?? 'JOUR';
        $bibType = $typeMap[$risType] ?? 'article';
        
        // Build BibTeX fields
        $bibFields = [];
        
        // Authors (AU tags)
        if (isset($fields['AU'])) {
            $authors = [];
            foreach ($fields['AU'] as $author) {
                // RIS authors are typically "Last, First" - keep as is for BibTeX
                $authors[] = trim($author);
            }
            $bibFields['author'] = implode(' and ', $authors);
        }
        
        // Title
        if (isset($fields['TI'])) {
            $bibFields['title'] = $fields['TI'][0];
        } elseif (isset($fields['T1'])) {
            $bibFields['title'] = $fields['T1'][0];
        }
        
        // Journal
        if (isset($fields['JO'])) {
            $bibFields['journal'] = $fields['JO'][0];
        } elseif (isset($fields['JF'])) {
            $bibFields['journal'] = $fields['JF'][0];
        } elseif (isset($fields['T2'])) {
            // T2 can be journal for articles or book title for chapters
            if ($bibType === 'article') {
                $bibFields['journal'] = $fields['T2'][0];
            } else {
                $bibFields['booktitle'] = $fields['T2'][0];
            }
        }
        
        // Year
        if (isset($fields['PY'])) {
            // PY can be "YYYY" or "YYYY/MM/DD" or "YYYY/MM/DD/"
            $year = $fields['PY'][0];
            if (preg_match('/^(\d{4})/', $year, $m)) {
                $bibFields['year'] = $m[1];
            }
        } elseif (isset($fields['Y1'])) {
            $year = $fields['Y1'][0];
            if (preg_match('/^(\d{4})/', $year, $m)) {
                $bibFields['year'] = $m[1];
            }
        } elseif (isset($fields['DA'])) {
            $year = $fields['DA'][0];
            if (preg_match('/^(\d{4})/', $year, $m)) {
                $bibFields['year'] = $m[1];
            }
        }
        
        // Volume
        if (isset($fields['VL'])) {
            $bibFields['volume'] = $fields['VL'][0];
        }
        
        // Issue/Number
        if (isset($fields['IS'])) {
            $bibFields['number'] = $fields['IS'][0];
        }
        
        // Pages
        $startPage = $fields['SP'][0] ?? null;
        $endPage = $fields['EP'][0] ?? null;
        if ($startPage && $endPage) {
            $bibFields['pages'] = "{$startPage}-{$endPage}";
        } elseif ($startPage) {
            $bibFields['pages'] = $startPage;
        }
        
        // DOI
        if (isset($fields['DO'])) {
            $doi = $fields['DO'][0];
            // Remove URL prefix if present
            $doi = preg_replace('/^https?:\/\/doi\.org\//', '', $doi);
            $bibFields['doi'] = $doi;
        }
        
        // Publisher
        if (isset($fields['PB'])) {
            $bibFields['publisher'] = $fields['PB'][0];
        }
        
        // ISBN
        if (isset($fields['SN'])) {
            $sn = $fields['SN'][0];
            // Could be ISBN or ISSN - ISBN has dashes and different format
            if (preg_match('/^[\d-]{10,17}$/', preg_replace('/[^0-9-]/', '', $sn))) {
                $bibFields['isbn'] = $sn;
            } else {
                $bibFields['issn'] = $sn;
            }
        }
        
        // Abstract
        if (isset($fields['AB'])) {
            $bibFields['abstract'] = $fields['AB'][0];
        } elseif (isset($fields['N2'])) {
            $bibFields['abstract'] = $fields['N2'][0];
        }
        
        // URL
        if (isset($fields['UR'])) {
            $bibFields['url'] = $fields['UR'][0];
        }
        
        // Keywords
        if (isset($fields['KW'])) {
            $bibFields['keywords'] = implode(', ', $fields['KW']);
        }
        
        // Generate a temporary citekey
        $citekey = 'temp_' . time();
        
        // Build BibTeX string
        $bibtex = "@{$bibType}{{$citekey},\n";
        foreach ($bibFields as $field => $value) {
            // Escape special LaTeX characters that could cause problems
            // & needs escaping in LaTeX, # is for string concatenation in BibTeX
            $value = preg_replace('/(?<!\\\\)&/', '\\&', $value);
            $bibtex .= "  {$field} = {{$value}},\n";
        }
        $bibtex = rtrim($bibtex, ",\n") . "\n}";
        
        return $bibtex;
    }
}

/**
 * Normalize a title for comparison (deduplication)
 */
function normalizeTitle(string $title): string {
    // Remove LaTeX braces and commands
    $title = preg_replace('/[{}$\\\\]/', '', $title);
    $title = preg_replace('/\\\\[a-zA-Z]+/', '', $title);
    // Lowercase
    $title = strtolower($title);
    // Normalize whitespace
    $title = preg_replace('/\s+/', ' ', $title);
    $title = trim($title);
    // Remove punctuation
    $title = preg_replace('/[.,;:!?\'"()\\[\\]-]/', '', $title);
    return $title;
}

/**
 * Generate citation key for an existing entry (for deduplication)
 * This version does NOT check for uniqueness - used when regenerating all keys
 */
function generateCitekeyForEntry(array $entry): string {
    $fields = $entry['fields'] ?? [];
    
    // Check for arXiv entry
    $archiveprefix = $fields['archiveprefix'] ?? '';
    $eprint = $fields['eprint'] ?? '';
    $doi = $fields['doi'] ?? '';
    $arxivId = null;
    
    if (preg_match('/^10\.48550\/arXiv\.(\d{4}\.\d{4,5})/i', $doi, $matches)) {
        $arxivId = $matches[1];
    } elseif (strtolower($archiveprefix) === 'arxiv' || preg_match('/^arXiv:/i', $eprint)) {
        $arxivId = preg_replace('/^arXiv:/i', '', $eprint);
    } elseif (preg_match('/^(\d{4}\.\d{4,5})(v\d+)?$/', $eprint, $matches)) {
        $arxivId = $matches[1];
    }
    
    if ($arxivId) {
        $cleanId = str_replace('.', '_', $arxivId);
        return 'arxiv_' . $cleanId;
    }
    
    // Check for Zenodo
    if (preg_match('/^10\.5281\/zenodo\.(\d+)$/i', $doi, $matches)) {
        $zenodoId = $matches[1];
        $year = $fields['year'] ?? date('Y');
        return 'zenodo_' . $zenodoId . '_' . $year;
    }
    
    // Check for software entries (detect by title patterns with version/revision)
    $title = $fields['title'] ?? '';
    $journal = $fields['journal'] ?? '';
    $booktitle = $fields['booktitle'] ?? '';
    $entryType = strtolower($entry['type'] ?? '');
    
    // Software detection: entries without journal/booktitle that have version patterns in title
    // Pattern matches: "Name XX (Revision Y.Z)", "Name~XX Revision Y.Z", "Name Version X.Y", etc.
    if (empty($journal) && empty($booktitle)) {
        // Clean title for analysis: remove braces/backslashes (keep letters together), tildes become spaces
        $cleanTitle = preg_replace('/[{}\\\\]/', '', $title);  // Remove braces and backslashes
        $cleanTitle = preg_replace('/~/', ' ', $cleanTitle);       // Tildes to spaces (LaTeX non-breaking space)
        $cleanTitle = preg_replace('/\s+/', ' ', trim($cleanTitle));
        
        // Pattern: Software name followed by version number and optional revision
        // Examples: "Gaussian 98 (Revision A.7)", "Gaussian 16 Revision C.01", "MATLAB R2023a"
        if (preg_match('/^(.+?)\s*(\d+)\s*[\(\s]*(?:Revision|Rev\.?|Version|Ver\.?|Release|R)\s*([A-Za-z]?\d*\.?\d*[a-z]?)/i', $cleanTitle, $matches)) {
            $softwareName = preg_replace('/[^a-z0-9]/', '', strtolower(trim($matches[1])));
            $majorVersion = $matches[2];
            $revision = preg_replace('/[^a-z0-9]/', '', strtolower($matches[3]));
            
            if ($softwareName && $majorVersion) {
                $key = $softwareName . '_' . $majorVersion;
                if ($revision) {
                    $key .= '_' . $revision;
                }
                return $key;
            }
        }
        
        // Simpler pattern: "Name Version" or "Name vX.Y" without explicit Revision keyword
        // Examples: "Python 3.12", "NumPy 1.24.0"
        if (preg_match('/^(.+?)\s+v?(\d+(?:\.\d+)*[a-z]?)$/i', $cleanTitle, $matches)) {
            $softwareName = preg_replace('/[^a-z0-9]/', '', strtolower(trim($matches[1])));
            $version = preg_replace('/[^a-z0-9]/', '', strtolower($matches[2]));
            
            if ($softwareName && $version) {
                return $softwareName . '_' . $version;
            }
        }
    }
    
    $journal = $fields['journal'] ?? '';
    $booktitle = $fields['booktitle'] ?? '';
    $volume = $fields['volume'] ?? '';
    $pages = $fields['pages'] ?? '';
    
    if (empty($pages) && isset($fields['article-number'])) {
        $artNum = $fields['article-number'];
        if (!preg_match('/^[a-z]+\.\d+[a-z]\d+$/i', $artNum)) {
            $pages = $artNum;
        }
    }
    
    $year = $fields['year'] ?? '';
    $title = $fields['title'] ?? '';
    
    // Extract first page
    if (strpos($pages, '-') !== false || strpos($pages, '--') !== false) {
        $pages = preg_split('/[-–—]+/', $pages)[0];
    }
    $pages = trim($pages);
    
    $ignoreWords = ['the', 'of', 'and', 'for', 'in', 'on', 'a', 'an', 'to', 'with'];
    
    // Use journal or booktitle (for conference proceedings)
    $sourceTitle = $journal ?: $booktitle;
    
    // Generate abbreviation: first letter of each word, ignoring articles and numeric words
    // Acronyms (all-uppercase words like NMR, MRI) include all letters
    // Hyphenated words (like Non-Cryst.) contribute a letter from each part
    $words = preg_split('/\s+/', $sourceTitle);
    $journalAbbr = '';
    foreach ($words as $word) {
        // Strip punctuation including parentheses and brackets
        $cleanWord = trim($word, '.,;:()[]');
        // Split on hyphens to handle words like "Non-Cryst."
        $parts = preg_split('/[-–—]/', $cleanWord);
        foreach ($parts as $part) {
            $part = trim($part, '.,;:()[]');
            $lowerPart = strtolower($part);
            // Single uppercase letters (A, B, C) are journal series designators, not articles
            $isSeriesLetter = (strlen($part) === 1 && preg_match('/^[A-Z]$/', $part));
            // Skip empty, stop words (unless series letter), and words starting with numbers
            if ($lowerPart !== '' && ($isSeriesLetter || !in_array($lowerPart, $ignoreWords)) && !preg_match('/^\d/', $lowerPart)) {
                // Check if word is an acronym (all uppercase, 2+ letters)
                if (strlen($part) >= 2 && preg_match('/^[A-Z]+$/', $part)) {
                    $journalAbbr .= $lowerPart;  // Include all letters of acronym
                } else {
                    $journalAbbr .= $lowerPart[0];  // Just first letter for regular words
                }
            }
        }
    }
    
    // Build citekey for journal articles
    // Sanitize parts to remove characters illegal in citekeys (commas, spaces, etc.)
    $sanitize = function($s) {
        return preg_replace('/[^a-zA-Z0-9]/', '', $s);
    };
    $parts = [];
    if ($journalAbbr) $parts[] = $journalAbbr;
    if ($volume) $parts[] = $sanitize($volume);
    if ($pages) $parts[] = $sanitize($pages);
    if ($year) $parts[] = $sanitize($year);
    
    if (!empty($parts) && $journalAbbr) {
        return implode('_', $parts);
    }
    
    // For books/non-journal entries: use first letter of each title word
    // Acronyms (all-uppercase like NMR) include all letters
    if ($title) {
        $cleanTitle = preg_replace('/[{}]/', '', $title);
        $titleWords = preg_split('/\s+/', $cleanTitle);
        $titleAbbr = '';
        foreach ($titleWords as $word) {
            $cleanWord = trim($word, '.,;:()[]');
            $lowerWord = strtolower($cleanWord);
            if ($lowerWord !== '' && !in_array($lowerWord, $ignoreWords)) {
                $firstChar = mb_substr($lowerWord, 0, 1);
                if (preg_match('/[a-z]/i', $firstChar)) {
                    // Check if word is an acronym (all uppercase, 2+ letters)
                    if (strlen($cleanWord) >= 2 && preg_match('/^[A-Z]+$/', $cleanWord)) {
                        $titleAbbr .= $lowerWord;  // Include all letters of acronym
                    } else {
                        $titleAbbr .= strtolower($firstChar);
                    }
                }
            }
        }
        
        if ($titleAbbr) {
            return $titleAbbr;
        }
    }
    
    // Fallback: author + year
    $author = $fields['author'] ?? '';
    if (empty($author)) {
        $author = $fields['editor'] ?? 'unknown';
    }
    $firstAuthor = preg_split('/\s+and\s+/i', $author)[0];
    if (strpos($firstAuthor, ',') !== false) {
        $lastName = trim(explode(',', $firstAuthor)[0]);
    } else {
        $nameParts = preg_split('/\s+/', trim($firstAuthor));
        $lastName = end($nameParts);
    }
    $lastName = preg_replace('/[^a-zA-Z]/', '', $lastName);
    $lastName = strtolower($lastName) ?: 'unknown';
    
    return $lastName . ($year ?: date('Y'));
}

/**
 * Generate citation key from entry fields
 * Format: journalabbr_volume_page_year
 */
function generateCitekey(array $fields, ?string $editingCitekey = null): string {
    // Check for arXiv entry - use arxiv_{id}_{year}
    // Detect by DOI, archiveprefix, or eprint containing arXiv ID pattern
    $archiveprefix = $fields['archiveprefix'] ?? '';
    $eprint = $fields['eprint'] ?? '';
    $doi = $fields['doi'] ?? '';
    $arxivId = null;
    
    // Check DOI first (10.48550/arXiv.2102.09844 or 10.48550/ARXIV.2102.09844)
    if (preg_match('/^10\.48550\/arXiv\.(\d{4}\.\d{4,5})/i', $doi, $matches)) {
        $arxivId = $matches[1];
    } elseif (strtolower($archiveprefix) === 'arxiv' || preg_match('/^arXiv:/i', $eprint)) {
        // Extract ID from eprint field (may be "arXiv:2102.09844" or just "2102.09844")
        $arxivId = preg_replace('/^arXiv:/i', '', $eprint);
    } elseif (preg_match('/^(\d{4}\.\d{4,5})(v\d+)?$/', $eprint, $matches)) {
        $arxivId = $matches[1];
    }
    
    if ($arxivId) {
        // Replace dots with underscores for cleaner citekey
        // arXiv ID is globally unique, no need for year suffix
        $cleanId = str_replace('.', '_', $arxivId);
        return 'arxiv_' . $cleanId;
    }
    
    // Check for Zenodo entry - use zenodo_{id}_{year}
    if (preg_match('/^10\.5281\/zenodo\.(\d+)$/i', $doi, $matches)) {
        $zenodoId = $matches[1];
        $year = $fields['year'] ?? date('Y');
        return 'zenodo_' . $zenodoId . '_' . $year;
    }
    
    // Check for software entries (detect by title patterns with version/revision)
    $title = $fields['title'] ?? '';
    $journal = $fields['journal'] ?? '';
    $booktitle = $fields['booktitle'] ?? '';
    
    // Software detection: entries without journal/booktitle that have version patterns in title
    if (empty($journal) && empty($booktitle)) {
        // Clean title for analysis: remove braces/backslashes (keep letters together), tildes become spaces
        $cleanTitle = preg_replace('/[{}\\\\]/', '', $title);  // Remove braces and backslashes
        $cleanTitle = preg_replace('/~/', ' ', $cleanTitle);       // Tildes to spaces (LaTeX non-breaking space)
        $cleanTitle = preg_replace('/\s+/', ' ', trim($cleanTitle));
        
        // Pattern: Software name followed by version number and optional revision
        if (preg_match('/^(.+?)\s*(\d+)\s*[\(\s]*(?:Revision|Rev\.?|Version|Ver\.?|Release|R)\s*([A-Za-z]?\d*\.?\d*[a-z]?)/i', $cleanTitle, $matches)) {
            $softwareName = preg_replace('/[^a-z0-9]/', '', strtolower(trim($matches[1])));
            $majorVersion = $matches[2];
            $revision = preg_replace('/[^a-z0-9]/', '', strtolower($matches[3]));
            
            if ($softwareName && $majorVersion) {
                $key = $softwareName . '_' . $majorVersion;
                if ($revision) {
                    $key .= '_' . $revision;
                }
                return $key;
            }
        }
        
        // Simpler pattern: "Name Version" or "Name vX.Y"
        if (preg_match('/^(.+?)\s+v?(\d+(?:\.\d+)*[a-z]?)$/i', $cleanTitle, $matches)) {
            $softwareName = preg_replace('/[^a-z0-9]/', '', strtolower(trim($matches[1])));
            $version = preg_replace('/[^a-z0-9]/', '', strtolower($matches[2]));
            
            if ($softwareName && $version) {
                return $softwareName . '_' . $version;
            }
        }
    }
    
    $volume = $fields['volume'] ?? '';
    $pages = $fields['pages'] ?? '';
    
    // Try article-number as fallback, but filter out manuscript IDs like "jacs.6c01081"
    if (empty($pages) && isset($fields['article-number'])) {
        $artNum = $fields['article-number'];
        // Manuscript IDs look like "jacs.6c01081" - lowercase letters, dot, digits, letter, digits
        if (!preg_match('/^[a-z]+\.\d+[a-z]\d+$/i', $artNum)) {
            $pages = $artNum;
        }
    }
    
    $year = $fields['year'] ?? '';
    
    // Extract first page if range given
    if (strpos($pages, '-') !== false || strpos($pages, '--') !== false) {
        $pages = preg_split('/[-–—]+/', $pages)[0];
    }
    $pages = trim($pages);
    
    // Words to ignore in abbreviations
    $ignoreWords = ['the', 'of', 'and', 'for', 'in', 'on', 'a', 'an', 'to', 'with'];
    
    // Use journal or booktitle (for conference proceedings)
    $sourceTitle = $journal ?: $booktitle;
    
    // Generate abbreviation: first letter of each word, ignoring articles and numeric words
    // Acronyms (all-uppercase words like NMR, MRI) include all letters
    // Hyphenated words (like Non-Cryst.) contribute a letter from each part
    $words = preg_split('/\s+/', $sourceTitle);
    $journalAbbr = '';
    foreach ($words as $word) {
        // Strip punctuation including parentheses and brackets
        $cleanWord = trim($word, '.,;:()[]');
        // Split on hyphens to handle words like "Non-Cryst."
        $parts = preg_split('/[-–—]/', $cleanWord);
        foreach ($parts as $part) {
            $part = trim($part, '.,;:()[]');
            $lowerPart = strtolower($part);
            // Single uppercase letters (A, B, C) are journal series designators, not articles
            $isSeriesLetter = (strlen($part) === 1 && preg_match('/^[A-Z]$/', $part));
            // Skip empty, stop words (unless series letter), and words starting with numbers
            if ($lowerPart !== '' && ($isSeriesLetter || !in_array($lowerPart, $ignoreWords)) && !preg_match('/^\d/', $lowerPart)) {
                // Check if word is an acronym (all uppercase, 2+ letters)
                if (strlen($part) >= 2 && preg_match('/^[A-Z]+$/', $part)) {
                    $journalAbbr .= $lowerPart;  // Include all letters of acronym
                } else {
                    $journalAbbr .= $lowerPart[0];  // Just first letter for regular words
                }
            }
        }
    }
    
    // Check for "in press" articles (journal but no volume and no pages)
    if ($journalAbbr && empty($volume) && empty($pages) && $year) {
        // Extract first author's last name
        $author = $fields['author'] ?? '';
        if (empty($author)) {
            $author = $fields['editor'] ?? '';
        }
        $firstAuthorLastName = '';
        if ($author) {
            $firstAuthor = preg_split('/\s+and\s+/i', $author)[0];
            if (strpos($firstAuthor, ',') !== false) {
                $firstAuthorLastName = trim(explode(',', $firstAuthor)[0]);
            } else {
                $nameParts = preg_split('/\s+/', trim($firstAuthor));
                $firstAuthorLastName = end($nameParts);
            }
            // Clean: keep only letters, preserve case for readability
            $firstAuthorLastName = preg_replace('/[^a-zA-Z]/', '', $firstAuthorLastName);
        }
        
        if ($firstAuthorLastName) {
            $citekey = $journalAbbr . '_' . $firstAuthorLastName . '_inpress_' . $year;
        } else {
            $citekey = $journalAbbr . '_inpress_' . $year;
        }
        
        // Check uniqueness and add suffix if needed
        $existingKeys = getExistingCitekeys($editingCitekey);
        if (!isset($existingKeys[$citekey])) {
            return $citekey;
        }
        return addLetterSuffix($citekey, $existingKeys);
    }
    
    // Build citekey for journal articles
    // Sanitize parts to remove characters illegal in citekeys (commas, spaces, etc.)
    $sanitize = function($s) {
        return preg_replace('/[^a-zA-Z0-9]/', '', $s);
    };
    $parts = [];
    if ($journalAbbr) $parts[] = $journalAbbr;
    if ($volume) $parts[] = $sanitize($volume);
    if ($pages) $parts[] = $sanitize($pages);
    if ($year) $parts[] = $sanitize($year);
    
    // If we have journal info, use journal-based citekey
    if (!empty($parts) && $journalAbbr) {
        return implode('_', $parts);
    }
    
    // For books/non-journal entries: use first letter of each title word
    // Acronyms (all-uppercase like NMR) include all letters
    if ($title) {
        // Clean title: remove braces and special chars
        $cleanTitle = preg_replace('/[{}]/', '', $title);
        $titleWords = preg_split('/\s+/', $cleanTitle);
        $titleAbbr = '';
        foreach ($titleWords as $word) {
            $cleanWord = trim($word, '.,;:()[]');
            $lowerWord = strtolower($cleanWord);
            if ($lowerWord !== '' && !in_array($lowerWord, $ignoreWords)) {
                // Get first letter (handle unicode)
                $firstChar = mb_substr($lowerWord, 0, 1);
                if (preg_match('/[a-z]/i', $firstChar)) {
                    // Check if word is an acronym (all uppercase, 2+ letters)
                    if (strlen($cleanWord) >= 2 && preg_match('/^[A-Z]+$/', $cleanWord)) {
                        $titleAbbr .= $lowerWord;  // Include all letters of acronym
                    } else {
                        $titleAbbr .= strtolower($firstChar);
                    }
                }
            }
        }
        
        if ($titleAbbr) {
            $citekey = $titleAbbr;
            
            // Check uniqueness, add author if needed
            $existingKeys = getExistingCitekeys($editingCitekey);
            
            if (!isset($existingKeys[$citekey])) {
                return $citekey;
            }
            
            // Not unique - try adding first author last name
            $author = $fields['author'] ?? '';
            if (empty($author)) {
                $author = $fields['editor'] ?? '';
            }
            
            if ($author) {
                $firstAuthor = preg_split('/\s+and\s+/i', $author)[0];
                if (strpos($firstAuthor, ',') !== false) {
                    $lastName = trim(explode(',', $firstAuthor)[0]);
                } else {
                    $nameParts = preg_split('/\s+/', trim($firstAuthor));
                    $lastName = end($nameParts);
                }
                $lastName = preg_replace('/[^a-zA-Z]/', '', $lastName);
                $lastName = strtolower($lastName);
                
                if ($lastName) {
                    $citekeyWithAuthor = $titleAbbr . '_' . $lastName;
                    if (!isset($existingKeys[$citekeyWithAuthor])) {
                        return $citekeyWithAuthor;
                    }
                    // Still not unique - add letter suffix
                    return addLetterSuffix($citekeyWithAuthor, $existingKeys);
                }
            }
            
            // No author available - add letter suffix to title abbr
            return addLetterSuffix($citekey, $existingKeys);
        }
    }
    
    // Ultimate fallback: author + year
    $author = $fields['author'] ?? '';
    if (empty($author)) {
        $author = $fields['editor'] ?? 'unknown';
    }
    $firstAuthor = preg_split('/\s+and\s+/i', $author)[0];
    if (strpos($firstAuthor, ',') !== false) {
        $lastName = trim(explode(',', $firstAuthor)[0]);
    } else {
        $nameParts = preg_split('/\s+/', trim($firstAuthor));
        $lastName = end($nameParts);
    }
    $lastName = preg_replace('/[^a-zA-Z]/', '', $lastName);
    $lastName = strtolower($lastName) ?: 'unknown';
    
    $citekey = $lastName . ($year ?: date('Y'));
    $existingKeys = getExistingCitekeys($editingCitekey);
    return addLetterSuffix($citekey, $existingKeys);
}

/**
 * Get existing citekeys, excluding the one being edited
 */
function getExistingCitekeys(?string $editingCitekey = null): array {
    $entries = readBibFile();
    $existingKeys = [];
    foreach ($entries as $entry) {
        if ($editingCitekey !== null && $entry['citekey'] === $editingCitekey) {
            continue;
        }
        $existingKeys[$entry['citekey']] = true;
    }
    return $existingKeys;
}

/**
 * Add letter suffix if citekey already exists
 */
function addLetterSuffix(string $citekey, array $existingKeys): string {
    if (!isset($existingKeys[$citekey])) {
        return $citekey;
    }
    
    $suffix = 'a';
    while (isset($existingKeys[$citekey . $suffix])) {
        $suffix++;
    }
    return $citekey . $suffix;
}

/**
 * Load proper names from JSON files for title capitalization protection
 * Uses static caching so files are only read once per request
 */
function loadProperNames(): array {
    static $properNames = null;
    
    if ($properNames !== null) {
        return $properNames;
    }
    
    $properNames = [];
    
    // Load base proper names
    $baseFile = __DIR__ . '/proper-names.json';
    if (file_exists($baseFile)) {
        $data = json_decode(file_get_contents($baseFile), true);
        if (is_array($data)) {
            foreach ($data as $key => $names) {
                if ($key !== '_comment' && is_array($names)) {
                    $properNames = array_merge($properNames, $names);
                }
            }
        }
    }
    
    // Load custom additions
    $customFile = __DIR__ . '/proper-names-custom.json';
    if (file_exists($customFile)) {
        $custom = json_decode(file_get_contents($customFile), true);
        if (is_array($custom) && isset($custom['custom']) && is_array($custom['custom'])) {
            $properNames = array_merge($properNames, $custom['custom']);
        }
    }
    
    return $properNames;
}

/**
 * Convert all-caps title to proper title case
 * Handles common lowercase words and preserves important uppercase patterns
 */
function convertToTitleCase(string $title): string {
    // Words that should be lowercase (unless first word)
    $lowercaseWords = ['a', 'an', 'the', 'and', 'but', 'or', 'for', 'nor', 'on', 'at', 
                       'to', 'by', 'of', 'in', 'with', 'as', 'vs', 'via'];
    
    // Chemical elements that should stay uppercase when standalone
    $elements = ['H', 'He', 'Li', 'Be', 'B', 'C', 'N', 'O', 'F', 'Ne', 'Na', 'Mg', 'Al', 
                 'Si', 'P', 'S', 'Cl', 'Ar', 'K', 'Ca', 'Fe', 'Cu', 'Zn', 'Br', 'I', 'Se'];
    
    // Split by word boundaries but preserve delimiters  
    // Include various hyphen/dash characters: -, –, —, ‐ (U+2010 hyphen)
    $parts = preg_split('/(\s+|[-–—‐:;,.])/u', $title, -1, PREG_SPLIT_DELIM_CAPTURE);
    $result = [];
    $isFirst = true;
    
    foreach ($parts as $part) {
        // Skip empty parts and delimiters
        if (trim($part) === '' || preg_match('/^[\s\-–—‐:;,.]+$/u', $part)) {
            $result[] = $part;
            // After colon, next word should be capitalized
            if (strpos($part, ':') !== false) {
                $isFirst = true;
            }
            continue;
        }
        
        $lowerPart = strtolower($part);
        
        // Check if it's a chemical element (1-2 letters)
        if (in_array($part, $elements) || in_array(ucfirst($lowerPart), $elements)) {
            $result[] = ucfirst($lowerPart);
        }
        // Roman numerals - keep uppercase
        elseif (preg_match('/^[IVXLCDM]+$/i', $part) && strlen($part) <= 5) {
            $result[] = strtoupper($part);
        }
        // First word or not a common lowercase word - capitalize
        elseif ($isFirst || !in_array($lowerPart, $lowercaseWords)) {
            $result[] = ucfirst($lowerPart);
        }
        // Common lowercase word
        else {
            $result[] = $lowerPart;
        }
        
        $isFirst = false;
    }
    
    return implode('', $result);
}

/**
 * Clean title: wrap capitalized words and formulas in braces, convert HTML to LaTeX
 */
function cleanTitle(string $title): string {
    // Convert HTML entities
    $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    
    // Detect all-caps titles and convert to title case
    // Only letters count - ignore numbers, symbols, spaces
    $letters = preg_replace('/[^a-zA-Z]/', '', $title);
    $uppercase = preg_replace('/[^A-Z]/', '', $letters);
    // If >80% of letters are uppercase, it's likely an all-caps title from old sources
    if (strlen($letters) > 10 && strlen($uppercase) / strlen($letters) > 0.8) {
        $title = convertToTitleCase($title);
    }
    
    // Convert MathML isotope notation to LaTeX
    // Pattern: <mml:mmultiscripts><mml:mi>ELEMENT</mml:mi><mml:mprescripts/><mml:none/><mml:mn>MASS</mml:mn></mml:mmultiscripts>
    $title = preg_replace_callback('/<mml:math[^>]*>.*?<mml:mmultiscripts><mml:mi[^>]*>([A-Za-z]+)<\/mml:mi><mml:mprescripts\/?><mml:none\/?><mml:mn>(\d+)<\/mml:mn><\/mml:mmultiscripts>.*?<\/mml:math>/si',
        function($m) { return '{$^{' . $m[2] . '}$' . $m[1] . '}'; }, $title);
    
    // Convert MathML presuperscript notation: <msup><mrow/><mrow><mn>N</mn></mrow></msup><mi>X</mi> -> $^{N}$X
    // Used for coupling constants like ²J, ³J in NMR
    $title = preg_replace_callback('/<mml:math[^>]*>.*?<mml:msup>\s*<mml:mrow\s*\/?>\s*<mml:mrow>\s*<mml:mn>(\d+)<\/mml:mn>\s*<\/mml:mrow>\s*<\/mml:msup>\s*<mml:mi>([A-Za-z]+)<\/mml:mi>.*?<\/mml:math>/si',
        function($m) { return '{$^{' . $m[1] . '}' . $m[2] . '$}'; }, $title);
    
    // Convert general MathML with msup (superscript): <msup><mi>X</mi><mn>N</mn></msup> -> X$^{N}$
    $title = preg_replace_callback('/<mml:math[^>]*>.*?<mml:msup>\s*<mml:mi>([A-Za-z]+)<\/mml:mi>\s*<mml:mn>(\d+)<\/mml:mn>\s*<\/mml:msup>.*?<\/mml:math>/si',
        function($m) { return $m[1] . '$^{' . $m[2] . '}$'; }, $title);
    
    // Convert general MathML with msub (subscript): <msub><mi>X</mi><mn>N</mn></msub> -> X$_{N}$
    $title = preg_replace_callback('/<mml:math[^>]*>.*?<mml:msub>\s*<mml:mi>([A-Za-z]+)<\/mml:mi>\s*<mml:mn>(\d+)<\/mml:mn>\s*<\/mml:msub>.*?<\/mml:math>/si',
        function($m) { return $m[1] . '$_{' . $m[2] . '}$'; }, $title);
    
    // Strip any remaining MathML tags but keep the text content
    $title = preg_replace('/<mml:[^>]+>/i', '', $title);
    $title = preg_replace('/<\/mml:[^>]+>/i', '', $title);
    
    // Normalize whitespace (MathML often has excessive spacing)
    $title = preg_replace('/\s+/', ' ', $title);
    $title = trim($title);
    
    // Convert degree symbol to LaTeX and protect capitalization
    // Handle temperatures like 22°C, 22 °C, 590°C → {22$^\circ$C}
    $title = preg_replace_callback('/(\d+)\s*°\s*([CKF])\b/', function($m) {
        return '{' . $m[1] . '$^\circ$' . $m[2] . '}';
    }, $title);
    // Handle standalone °C, °K, °F (without preceding number)
    $title = preg_replace_callback('/°([CKF])\b/', function($m) {
        return '$^\circ$' . $m[1];
    }, $title);
    // Handle any remaining standalone degree symbols (e.g., 45°)
    $title = str_replace('°', '$^\circ$', $title);
    
    // Convert common HTML tags to LaTeX
    $title = preg_replace('/<sup>([^<]+)<\/sup>/i', '$^{$1}$', $title);
    $title = preg_replace('/<sub>([^<]+)<\/sub>/i', '$_{$1}$', $title);
    $title = preg_replace('/<i>([^<]+)<\/i>/i', '\\textit{$1}', $title);
    $title = preg_replace('/<em>([^<]+)<\/em>/i', '\\textit{$1}', $title);
    $title = preg_replace('/<b>([^<]+)<\/b>/i', '\\textbf{$1}', $title);
    $title = preg_replace('/<strong>([^<]+)<\/strong>/i', '\\textbf{$1}', $title);
    $title = strip_tags($title);
    
    // Convert plain text chemical formulas (no HTML tags): SiO2 -> {SiO$_{2}$}
    // Match formulas with at least 2 elements where at least one has a subscript number
    $title = preg_replace_callback('/\b([A-Z][a-z]?\d*(?:[A-Z][a-z]?\d*)*[A-Z][a-z]?\d+|[A-Z][a-z]?\d+(?:[A-Z][a-z]?\d*)+)\b/', function($m) {
        $match = $m[0];
        preg_match_all('/[A-Z]/', $match, $caps);
        if (count($caps[0]) >= 2 && preg_match('/[A-Z][a-z]?\d/', $match)) {
            return '{' . preg_replace('/([A-Z][a-z]?)(\d+)/', '$1$_{$2}$', $match) . '}';
        }
        return $match;
    }, $title);
    // Also handle simple compounds in hyphenated contexts: CaO-MgO -> {CaO}-{MgO}
    $title = preg_replace('/\b([A-Z][a-z]?)([A-Z][a-z]?)\b(?=-)/', '{$1$2}', $title);
    $title = preg_replace('/(?<=-)\b([A-Z][a-z]?)([A-Z][a-z]?)\b/', '{$1$2}', $title);
    
    // Wrap chemical formulas to protect capitalization in BibTeX
    // Match element (optional subscript) followed by element+subscript sequences
    // SiP$_{2}$O$_{7}$ -> {SiP$_{2}$O$_{7}$}, Na$_{4}$P$_{2}$O$_{7}$ -> {Na$_{4}$P$_{2}$O$_{7}$}
    $title = preg_replace('/(?<!\{)([A-Z][a-z]?(?:\$_\{\d+\}\$)?(?:[A-Z][a-z]?\$_\{\d+\}\$)+)/', '{$1}', $title);
    
    // Wrap Q-species and similar notations: Q$^{3}$ -> {Q$^{3}$}, T$^{n}$ -> {T$^{n}$}
    // Common in NMR/glass science for structural units
    $title = preg_replace('/(?<!\{)\b([A-Z])\$\^\{(\d+)\}\$/', '{$1$^{$2}$}', $title);
    
    // Check if title already has LaTeX notation (from JS htmlToLatex)
    // This includes isotopes like $^{29}$Si or subscripts like $_{4}$ from chemical formulas
    $hasLatexMath = preg_match('/\$[\^_]/', $title);
    
    if (!$hasLatexMath) {
        // Wrap isotope notation: $^{num}$Element or $^num$Element (e.g., $^{29}$Si, $^{27}$Al)
        // Match math formula followed by 1-2 uppercase letters (element symbols)
        $title = preg_replace_callback('/(?<!\{)(\$[^$]+\$)([A-Z][a-z]?)(?!\})/', function($m) {
            return '{' . $m[1] . $m[2] . '}';
        }, $title);
        
        // Wrap standalone math formulas (e.g., $J$, $T_1$) - require 2+ chars to avoid matching elements
        $title = preg_replace_callback('/(?<!\{)(\$[^$]{2,}\$)(?![A-Za-z])(?!\})/', function($m) {
            return '{' . $m[1] . '}';
        }, $title);
    }
    // If already has LaTeX math, skip wrapping to avoid double-processing
    
    // Wrap number + uppercase letter combinations (e.g., 2D, 3D, 1H, 13C) - but skip if already in $...$
    $title = preg_replace_callback('/(?<!\{)(?<!\$)\b(\d+[A-Z]+)\b(?!\})(?!\$)/', function($m) {
        return '{' . $m[1] . '}';
    }, $title);
    
    // Wrap scientific proper names to protect capitalization (loaded from JSON)
    $properNames = loadProperNames();
    if (!empty($properNames)) {
        $properNamesPattern = '/(?<!\{)\b(' . implode('|', $properNames) . ')\b(?!\})/';
        $title = preg_replace($properNamesPattern, '{$1}', $title);
    }
    
    // Wrap roman numerals in common contexts (for single-letter numerals like I, V, X)
    // MUST run BEFORE all-caps pattern to handle (II) correctly
    // In parentheses (oxidation states): Iron(II) -> Iron({II}), Ce(III) -> Ce({III})
    $title = preg_replace('/\(([IVXLCDM]+)\)/', '({$1})', $title);
    // After colon or period with space
    $title = preg_replace('/([:.]\s*)([IVXLCDM]+)([\.,;:\s]|$)/', '$1{$2}$3', $title);
    // After words like Part, Section, Volume, Chapter, Phase, Type, Figure, Table
    $title = preg_replace('/\b(Part|Section|Volume|Chapter|Phase|Type|Figure|Table|Fig|Tab|No|Nr)\s+([IVXLCDM]+)\b/i', '$1 {$2}', $title);
    
    // Wrap fully capitalized words (2+ chars) in braces if not already
    $title = preg_replace_callback('/(?<!\{)\b([A-Z]{2,})\b(?!\})/', function($m) {
        return '{' . $m[1] . '}';
    }, $title);
    
    return $title;
}

/**
 * Read and parse the BibTeX file
 */
function readBibFile(): array {
    if (!file_exists(BIB_FILE)) {
        return [];
    }
    
    $content = file_get_contents(BIB_FILE);
    if ($content === false) {
        throw new Exception('Failed to read BibTeX file');
    }
    
    return BibTeXParser::parse($content);
}

/**
 * Write entries to the BibTeX file with safety measures
 */
function writeBibFile(array $entries): void {
    // Create backup
    if (file_exists(BIB_FILE)) {
        copy(BIB_FILE, BACKUP_FILE);
    }
    
    $content = BibTeXParser::format($entries);
    
    // Write to temp file first
    $tempFile = BIB_FILE . '.tmp';
    
    $fp = fopen($tempFile, 'w');
    if (!$fp) {
        throw new Exception('Failed to open temp file for writing');
    }
    
    // Get exclusive lock
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        throw new Exception('Failed to acquire file lock');
    }
    
    fwrite($fp, $content);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    
    // Atomic rename
    if (!rename($tempFile, BIB_FILE)) {
        unlink($tempFile);
        throw new Exception('Failed to save BibTeX file');
    }
}

/**
 * Find entry by citekey
 */
function findEntry(array $entries, string $citekey): ?int {
    foreach ($entries as $index => $entry) {
        if ($entry['citekey'] === $citekey) {
            return $index;
        }
    }
    return null;
}

/**
 * Find entry by DOI
 */
function findEntryByDoi(array $entries, string $doi): ?int {
    $doi = strtolower(trim($doi));
    foreach ($entries as $index => $entry) {
        if (isset($entry['fields']['doi'])) {
            if (strtolower(trim($entry['fields']['doi'])) === $doi) {
                return $index;
            }
        }
    }
    return null;
}

/**
 * ==================== Aliases, Search, Diff, Validation, Change Log ====================
 * Helpers for the read-only API actions (find, status, diff, export_subset, changelog),
 * for citekey aliases stored in the "ids" field, and for the change log.
 */

/**
 * Normalize a DOI for comparison (lowercase, no resolver prefix)
 */
function normalizeDoi(string $doi): string {
    $doi = strtolower(trim($doi));
    return preg_replace('/^(https?:\/\/(dx\.)?doi\.org\/|doi:\s*)/', '', $doi);
}

/**
 * Citekey aliases (former keys) of an entry, stored as a comma-separated "ids" field.
 * Biber reads "ids" natively; BibTeX ignores it.
 */
function getAliases(array $entry): array {
    $raw = $entry['fields']['ids'] ?? '';
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $aliases = array_filter(array_map('trim', explode(',', $raw)), fn($a) => $a !== '');
    return array_values(array_unique($aliases));
}

/**
 * Record former citekeys on an entry, skipping its own key and repeats
 */
function addAliases(array &$entry, array $oldKeys): void {
    $aliases = getAliases($entry);
    foreach ($oldKeys as $old) {
        $old = trim((string)$old);
        if ($old !== '' && $old !== $entry['citekey'] && !in_array($old, $aliases, true)) {
            $aliases[] = $old;
        }
    }
    $aliases = array_values(array_filter($aliases, fn($a) => $a !== $entry['citekey']));
    if (empty($aliases)) {
        unset($entry['fields']['ids']);
    } else {
        $entry['fields']['ids'] = implode(', ', $aliases);
    }
}

/**
 * Find the entry that lists $key among its aliases
 */
function findEntryByAlias(array $entries, string $key): ?int {
    foreach ($entries as $index => $entry) {
        if (in_array($key, getAliases($entry), true)) {
            return $index;
        }
    }
    return null;
}

/**
 * Resolve a key to an entry index, by citekey first and then by alias
 */
function resolveKey(array $entries, string $key): ?array {
    $index = findEntry($entries, $key);
    if ($index !== null) {
        return ['index' => $index, 'via' => 'citekey'];
    }
    $index = findEntryByAlias($entries, $key);
    if ($index !== null) {
        return ['index' => $index, 'via' => 'alias'];
    }
    return null;
}

/**
 * Unicode characters that pdfLaTeX commonly cannot typeset from a .bib file,
 * with a suggested LaTeX replacement.
 */
function unicodeLatexMap(): array {
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = [
        "\u{2264}" => '$\\leq$', "\u{2265}" => '$\\geq$', "\u{00D7}" => '$\\times$', "\u{00F7}" => '$\\div$',
        "\u{00B1}" => '$\\pm$', "\u{00B7}" => '$\\cdot$', "\u{22C5}" => '$\\cdot$', "\u{00B0}" => '$^\\circ$',
        "\u{2212}" => '$-$', "\u{2013}" => '--', "\u{2014}" => '---', "\u{2010}" => '-', "\u{2011}" => '-',
        "\u{2019}" => "'", "\u{2018}" => '`', "\u{201C}" => '``', "\u{201D}" => "''", "\u{2026}" => '\\ldots{}',
        "\u{2192}" => '$\\rightarrow$', "\u{2190}" => '$\\leftarrow$', "\u{2194}" => '$\\leftrightarrow$',
        "\u{2248}" => '$\\approx$', "\u{223C}" => '$\\sim$', "\u{221E}" => '$\\infty$', "\u{2032}" => "$'$", "\u{2033}" => "$''$",
        "\u{00B5}" => '$\\mu$', "\u{00B2}" => '$^2$', "\u{00B3}" => '$^3$', "\u{00B9}" => '$^1$',
        "\u{00A0}" => '~', "\u{2009}" => '\\,', "\u{202F}" => '\\,', "\u{200B}" => '', "\u{FEFF}" => '', "\u{00AD}" => '',
        "\u{03B1}" => '$\\alpha$', "\u{03B2}" => '$\\beta$', "\u{03B3}" => '$\\gamma$', "\u{03B4}" => '$\\delta$',
        "\u{03B5}" => '$\\epsilon$', "\u{03B6}" => '$\\zeta$', "\u{03B7}" => '$\\eta$', "\u{03B8}" => '$\\theta$',
        "\u{03BA}" => '$\\kappa$', "\u{03BB}" => '$\\lambda$', "\u{03BC}" => '$\\mu$', "\u{03BD}" => '$\\nu$',
        "\u{03C0}" => '$\\pi$', "\u{03C1}" => '$\\rho$', "\u{03C3}" => '$\\sigma$', "\u{03C4}" => '$\\tau$',
        "\u{03C6}" => '$\\phi$', "\u{03C7}" => '$\\chi$', "\u{03C8}" => '$\\psi$', "\u{03C9}" => '$\\omega$',
        "\u{0393}" => '$\\Gamma$', "\u{0394}" => '$\\Delta$', "\u{0398}" => '$\\Theta$', "\u{039B}" => '$\\Lambda$',
        "\u{03A0}" => '$\\Pi$', "\u{03A3}" => '$\\Sigma$', "\u{03A6}" => '$\\Phi$', "\u{03A8}" => '$\\Psi$', "\u{03A9}" => '$\\Omega$',
    ];
    $digits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
    foreach ($digits as $n => $d) {
        $map[mb_chr(0x2080 + $n, 'UTF-8')] = '$_' . $d . '$';
        if ($n === 0 || $n >= 4) {
            $map[mb_chr(0x2070 + $n, 'UTF-8')] = '$^' . $d . '$';
        }
    }
    return $map;
}

/**
 * Fields whose text BibTeX typesets, and which are therefore checked for LaTeX structure
 */
function latexTypesetFields(): array {
    return ['author', 'editor', 'title', 'booktitle', 'journal', 'publisher', 'series', 'school',
        'institution', 'organization', 'address', 'note', 'howpublished', 'edition', 'pages',
        'volume', 'number', 'year', 'month', 'type'];
}

/**
 * Structural LaTeX checks that character tests cannot make: HTML left over from publishers'
 * metadata, unbalanced or nested math, commands used in the wrong mode, and formulas set in math.
 * Returns [error messages, style messages, value with the fixes that are safe to make].
 * Mirrored by latexStructureIssues() in app.js.
 */
function latexStructureIssues(string $field, string $value, string $fixed): array {
    $errors = [];
    $style = [];

    // HTML entities and markup (any field)
    if (preg_match_all('/&(amp|lt|gt|nbsp|quot);/', $value, $m)) {
        $errors[] = "HTML entity in {$field}: " . implode(', ', array_unique($m[0]));
        $fixed = strtr($fixed, ['&amp;' => '\\&', '&lt;' => '$<$', '&gt;' => '$>$', '&nbsp;' => '~', '&quot;' => '"']);
    }
    if (!in_array(strtolower($field), latexTypesetFields(), true)) {
        return [$errors, $style, $fixed];
    }
    if (preg_match_all('/<\/?(?:sub|sup|i|b|em|strong|scp|mml:[a-z]+)\b[^>]*>|\[(?:sub|sup) [^\]]*\]/i', $value, $m)) {
        $errors[] = "HTML or publisher markup in {$field}: " . implode(', ', array_slice(array_unique($m[0]), 0, 4));
    }

    // Split into text and math on unescaped $
    $work = preg_replace('/\\\\(?:url|href|verb)\s*\{[^{}]*\}/', '', $value);
    $work = str_replace('\\$', '', $work);
    $parts = explode('$', $work);
    if (count($parts) % 2 === 0) {
        $errors[] = "Unbalanced \$ in {$field} (write a literal dollar sign as \\\$)";
        return [$errors, $style, $fixed];
    }

    $mathOnly = 'alpha|beta|gamma|delta|epsilon|varepsilon|zeta|eta|theta|kappa|lambda|mu|nu|xi|pi|rho|sigma|tau|phi|varphi|chi|psi|omega'
        . '|Gamma|Delta|Theta|Lambda|Pi|Sigma|Phi|Psi|Omega|bar|hat|vec|overline|cdot|cdots|times|pm|leq|geq|neq|approx|sim'
        . '|infty|rightarrow|leftarrow|leftrightarrow|partial|nabla|frac|sqrt|circ|prime|dagger';
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            // Text
            if (preg_match_all('/\\\\(?:' . $mathOnly . ')(?![A-Za-z])/', $part, $m)) {
                $errors[] = "Math command outside \$...\$ in {$field}: " . implode(', ', array_unique($m[0]));
            }
            if (preg_match('/(?<!\\\\)[_^]/', $part, $m)) {
                $errors[] = "'{$m[0]}' outside \$...\$ in {$field}";
            }
            continue;
        }
        // Math
        $shown = '$' . $part . '$';
        $plain = str_replace(['\\{', '\\}'], '', $part);
        if (substr_count($plain, '{') !== substr_count($plain, '}')) {
            $errors[] = "Nested or broken math in {$field}: {$shown}";
            continue;
        }
        if (preg_match('/_(?:\{[^{}]*\}|[^{\\\\\s])\s*_|\^(?:\{[^{}]*\}|[^{\\\\\s])\s*\^/', $part)) {
            $errors[] = "Double subscript or superscript in {$field}: {$shown}";
        }
        if (preg_match_all('/\\\\text(?:endash|emdash|quote[a-z]+)\b|\\\\(?:l|L|o|O|ss|ae|AE|aa|AA)(?![A-Za-z])/', $part, $m)) {
            $errors[] = "Text command inside math in {$field}: " . implode(', ', array_unique($m[0]));
        }
        if (preg_match('/[^\x00-\x7F]/', $part)) {
            $errors[] = "Non-ASCII character inside math in {$field}: {$shown}";
            $fixed = $value; // the character replacements are written for text, not math: correct by hand
        }
        $bare = preg_replace('/\\\\(?:mathrm|mathit|mathbf|mbox|hbox|text|textrm|textit|textbf)\s*\{(?:[^{}]|\{[^{}]*\})*\}/', '', $part);
        $bare = preg_replace('/\\\\[A-Za-z]+/', '', $bare);
        if (preg_match('/[A-Za-z]{2,}/', $bare)) {
            $style[] = "Letters in math mode print in italics in {$field}: {$shown} (write a formula as {SiO\$_{2}\$}, a label with \\mathrm{})";
        }
    }
    return [$errors, $style, $fixed];
}

/**
 * Check an entry's fields for text that breaks or mis-renders in LaTeX.
 * Returns a list of issues: field, type, severity, message, and (when one is known) a suggested fix.
 * severity "error": likely to stop or corrupt a LaTeX build (unescaped & % #, symbols, Greek, private-use,
 *   HTML entities or markup, unbalanced or nested math, commands used in the wrong mode).
 * severity "style": compiles but is better written otherwise (dashes, curly quotes, formulas set in math).
 * Accented Latin letters are accepted. Link-like fields are not checked.
 */
function findLatexIssues(array $fields): array {
    $issues = [];
    $skip = ['url', 'doi', 'eprint', 'file', 'ids'];
    $map = unicodeLatexMap();

    foreach ($fields as $field => $value) {
        if (!is_string($value) || in_array(strtolower((string)$field), $skip, true)) {
            continue;
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            $issues[] = ['field' => $field, 'type' => 'invalid_utf8', 'message' => "Invalid UTF-8 in {$field}"];
            continue;
        }

        $fixed = $value;
        $escapes = [
            'unescaped_ampersand' => ['&', '/(?<!\\\\)&(?!amp;|lt;|gt;|nbsp;|quot;)/', '\\&'],
            'unescaped_percent' => ['%', '/(?<!\\\\)%/', '\\%'],
            'unescaped_hash' => ['#', '/(?<!\\\\)#/', '\\#'],
        ];
        $messages = [];
        $severity = 'style';
        foreach ($escapes as $type => [$char, $pattern, $replacement]) {
            if (preg_match($pattern, $fixed)) {
                $severity = 'error';
                $messages[] = "Unescaped '{$char}' in {$field}";
                $fixed = preg_replace($pattern, addcslashes($replacement, '\\'), $fixed);
            }
        }

        // Characters outside ASCII and accented Latin letters
        $unfixable = [];
        if (preg_match_all('/[^\x{0000}-\x{007F}\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{024F}]/u', $value, $m)) {
            $described = [];
            $hard = false;
            foreach (array_unique($m[0]) as $ch) {
                $ord = mb_ord($ch, 'UTF-8');
                $code = sprintf('U+%04X', $ord);
                // Latin-1 symbols, dashes, curly quotes and the ellipsis compile with pdfLaTeX
                $compiles = ($ord >= 0x00A0 && $ord <= 0x00BF) || $ord === 0x00D7 || $ord === 0x00F7
                    || in_array($ord, [0x2013, 0x2014, 0x2018, 0x2019, 0x201C, 0x201D, 0x2026], true);
                if (!$compiles) {
                    $hard = true;
                }
                $printable = preg_match('/[\p{C}\p{Z}]/u', $ch) ? '' : "\"{$ch}\" ";
                $described[] = $printable . $code;
                if (!array_key_exists($ch, $map)) {
                    $unfixable[] = $code;
                }
            }
            if ($hard) {
                $severity = 'error';
                $messages[] = "Characters that may not compile in LaTeX in {$field}: " . implode(', ', $described);
            } else {
                $messages[] = "Typographic characters better written in LaTeX in {$field}: " . implode(', ', $described);
            }
            $fixed = strtr($fixed, $map);
        }

        // Structure: HTML leftovers, math mode, commands in the wrong mode
        [$structErrors, $structStyle, $fixed] = latexStructureIssues((string)$field, $value, $fixed);
        if (!empty($structErrors)) {
            $severity = 'error';
        }
        foreach (array_merge($structErrors, $structStyle) as $structMessage) {
            $messages[] = $structMessage;
        }

        if (!empty($messages)) {
            $issue = ['field' => $field, 'type' => 'latex', 'severity' => $severity, 'message' => implode('; ', $messages), 'value' => $value];
            if ($fixed !== $value) {
                $issue['fix'] = $fixed;
            }
            if (!empty($unfixable)) {
                $issue['needsManualFix'] = $unfixable;
            }
            $issues[] = $issue;
        }
    }
    return $issues;
}

/**
 * Who is making this request, for the change log
 */
function currentUser(): string {
    if (!empty($GLOBALS['BIBLIO_TOKEN_AUTH'])) {
        return 'api-token';
    }
    return $_SERVER['PHP_AUTH_USER'] ?? $_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? 'local';
}

/**
 * Append one record to the change log (one JSON object per line). Never fails a request.
 */
function logChange(string $action, array $details = []): void {
    $record = array_merge([
        'time' => gmdate('Y-m-d\TH:i:s\Z'),
        'user' => currentUser(),
        'action' => $action,
    ], $details);
    @file_put_contents(CHANGELOG_FILE, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * Read the change log, newest first, optionally only records after an ISO time
 */
function readChangeLog(int $limit = 200, string $since = ''): array {
    if (!file_exists(CHANGELOG_FILE)) {
        return [];
    }
    $lines = file(CHANGELOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $records = [];
    for ($i = count($lines) - 1; $i >= 0 && count($records) < $limit; $i--) {
        $record = json_decode($lines[$i], true);
        if (!is_array($record)) {
            continue;
        }
        if ($since !== '' && strcmp($record['time'] ?? '', $since) <= 0) {
            break;
        }
        $records[] = $record;
    }
    return $records;
}

/**
 * Fields compared when deciding whether two copies of an entry differ
 */
function normalizedEntryFields(array $entry): array {
    $fields = [];
    foreach ($entry['fields'] as $name => $value) {
        $fields[strtolower((string)$name)] = trim(preg_replace('/\s+/', ' ', (string)$value));
    }
    ksort($fields);
    return $fields;
}

/**
 * Search entries. Criteria (all optional, combined with AND):
 *   doi, citekey (matches aliases too), author, title, year, q (free text; every word must match)
 */
function searchEntries(array $entries, array $criteria, int $limit = 25): array {
    $doi = isset($criteria['doi']) ? normalizeDoi((string)$criteria['doi']) : '';
    $citekey = trim((string)($criteria['citekey'] ?? ''));
    $author = strtolower(trim((string)($criteria['author'] ?? '')));
    $title = trim((string)($criteria['title'] ?? ''));
    $year = trim((string)($criteria['year'] ?? ''));
    $words = preg_split('/\s+/', strtolower(trim((string)($criteria['q'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY);
    $titleNorm = $title !== '' ? normalizeTitle($title) : '';

    if ($doi === '' && $citekey === '' && $author === '' && $title === '' && $year === '' && empty($words)) {
        return [];
    }

    $results = [];
    foreach ($entries as $entry) {
        $fields = $entry['fields'];
        $matchedBy = [];

        if ($doi !== '') {
            if (empty($fields['doi']) || normalizeDoi($fields['doi']) !== $doi) continue;
            $matchedBy[] = 'doi';
        }
        if ($citekey !== '') {
            if ($entry['citekey'] === $citekey) {
                $matchedBy[] = 'citekey';
            } elseif (in_array($citekey, getAliases($entry), true)) {
                $matchedBy[] = 'alias';
            } else {
                continue;
            }
        }
        if ($author !== '') {
            if (strpos(strtolower($fields['author'] ?? ($fields['editor'] ?? '')), $author) === false) continue;
            $matchedBy[] = 'author';
        }
        if ($year !== '') {
            if (trim((string)($fields['year'] ?? '')) !== $year) continue;
            $matchedBy[] = 'year';
        }
        if ($titleNorm !== '') {
            if (strpos(normalizeTitle($fields['title'] ?? ''), $titleNorm) === false) continue;
            $matchedBy[] = 'title';
        }
        if (!empty($words)) {
            $haystack = strtolower(implode(' ', [
                $entry['citekey'], $fields['ids'] ?? '', $fields['author'] ?? '', $fields['editor'] ?? '',
                $fields['title'] ?? '', $fields['journal'] ?? '', $fields['booktitle'] ?? '',
                $fields['year'] ?? '', $fields['doi'] ?? ''
            ]));
            foreach ($words as $word) {
                if (strpos($haystack, $word) === false) continue 2;
            }
            $matchedBy[] = 'q';
        }

        $entry['matchedBy'] = $matchedBy;
        $entry['aliases'] = getAliases($entry);
        $results[] = $entry;
        if (count($results) >= $limit) break;
    }
    return $results;
}

/**
 * Compare the database with another .bib file (for example, a manuscript's copy).
 */
function diffBib(array $online, array $other): array {
    $onlineByKey = [];
    $aliasToKey = [];
    $doiToKey = [];
    $titleToKey = [];
    foreach ($online as $entry) {
        $onlineByKey[$entry['citekey']] = $entry;
        foreach (getAliases($entry) as $alias) {
            $aliasToKey[$alias] = $entry['citekey'];
        }
        if (!empty($entry['fields']['doi'])) {
            $doiToKey[normalizeDoi($entry['fields']['doi'])] = $entry['citekey'];
        }
        if (!empty($entry['fields']['title'])) {
            $t = normalizeTitle($entry['fields']['title']);
            if (strlen($t) > 10) $titleToKey[$t] = $entry['citekey'];
        }
    }

    $otherKeys = [];
    $onlyOther = [];
    $different = [];
    $identical = 0;

    foreach ($other as $entry) {
        $key = $entry['citekey'];
        $otherKeys[$key] = true;

        if (isset($onlineByKey[$key])) {
            $a = normalizedEntryFields($onlineByKey[$key]);
            $b = normalizedEntryFields($entry);
            unset($a['ids'], $b['ids']);
            $changed = [];
            foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $name) {
                if (($a[$name] ?? null) !== ($b[$name] ?? null)) {
                    $changed[] = ['field' => $name, 'database' => $a[$name] ?? null, 'other' => $b[$name] ?? null];
                }
            }
            if (strtolower($onlineByKey[$key]['type']) !== strtolower($entry['type'])) {
                $changed[] = ['field' => '(type)', 'database' => $onlineByKey[$key]['type'], 'other' => $entry['type']];
            }
            if (empty($changed)) {
                $identical++;
            } else {
                $different[] = ['citekey' => $key, 'fields' => $changed];
            }
            continue;
        }

        // Not in the database under this key: is it there under another key?
        $match = null;
        if (isset($aliasToKey[$key])) {
            $match = ['citekey' => $aliasToKey[$key], 'matchType' => 'alias'];
        } elseif (!empty($entry['fields']['doi']) && isset($doiToKey[normalizeDoi($entry['fields']['doi'])])) {
            $match = ['citekey' => $doiToKey[normalizeDoi($entry['fields']['doi'])], 'matchType' => 'doi'];
        } elseif (!empty($entry['fields']['title'])) {
            $t = normalizeTitle($entry['fields']['title']);
            if (strlen($t) > 10 && isset($titleToKey[$t])) {
                $match = ['citekey' => $titleToKey[$t], 'matchType' => 'title'];
            }
        }
        $onlyOther[] = [
            'citekey' => $key,
            'title' => $entry['fields']['title'] ?? '',
            'inDatabaseAs' => $match
        ];
    }

    $onlyDatabase = [];
    foreach ($online as $entry) {
        if (!isset($otherKeys[$entry['citekey']])) {
            $onlyDatabase[] = $entry['citekey'];
        }
    }

    return [
        'inSync' => empty($onlyDatabase) && empty($onlyOther) && empty($different),
        'databaseCount' => count($online),
        'otherCount' => count($other),
        'identicalCount' => $identical,
        'onlyInDatabase' => $onlyDatabase,
        'onlyInOther' => $onlyOther,
        'different' => $different
    ];
}

/**
 * Citation keys in a LaTeX .aux file (BibTeX \citation{...} and biber \abx@aux@cite{...}{...})
 */
function extractKeysFromAux(string $aux): array {
    $keys = [];
    if (preg_match_all('/\\\\citation\{([^}]*)\}/', $aux, $m)) {
        foreach ($m[1] as $group) {
            foreach (explode(',', $group) as $key) {
                $keys[] = trim($key);
            }
        }
    }
    if (preg_match_all('/\\\\abx@aux@cite\{[^}]*\}\{([^}]*)\}/', $aux, $m)) {
        foreach ($m[1] as $key) {
            $keys[] = trim($key);
        }
    }
    $keys = array_filter($keys, fn($k) => $k !== '' && $k !== '*');
    return array_values(array_unique($keys));
}

/**
 * Text of an uploaded file ("file") or of a JSON/form field, whichever is present
 */
function inputText(array $input, string $field): string {
    if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
        $content = file_get_contents($_FILES['file']['tmp_name']);
        return $content === false ? '' : $content;
    }
    $value = $input[$field] ?? '';
    return is_string($value) ? $value : '';
}

/**
 * Read-only API token. Disabled unless the token file exists and is non-empty.
 * Returns true when the request carries a valid token, false when it carries none.
 * A request that carries a wrong token, or any token while none is configured, is refused.
 */
function authenticateToken(): bool {
    $given = $_SERVER['HTTP_X_BIBLIO_TOKEN'] ?? '';
    if ($given === '') {
        return false;
    }
    $expected = file_exists(API_TOKEN_FILE) ? trim((string)@file_get_contents(API_TOKEN_FILE)) : '';
    if (strlen($expected) < 24 || !hash_equals($expected, $given)) {
        errorResponse('Invalid API token', 401);
    }
    return true;
}

/**
 * Handle the actions that only read the database. These need no session lock.
 */
function handleReadOnlyAction(string $action, array $input): void {
    switch ($action) {
        case 'find':
            $limit = max(1, min(200, (int)($input['limit'] ?? 25)));
            $results = searchEntries(readBibFile(), $input, $limit);
            jsonResponse(['count' => count($results), 'entries' => $results]);
            break;

        case 'status':
            $entries = readBibFile();
            $problems = 0;
            foreach ($entries as $entry) {
                foreach (findLatexIssues($entry['fields']) as $issue) {
                    if ($issue['severity'] === 'error') {
                        $problems++;
                        break;
                    }
                }
            }
            $exists = file_exists(BIB_FILE);
            $lastChange = readChangeLog(1);
            jsonResponse([
                'entryCount' => count($entries),
                'sha256' => $exists ? hash_file('sha256', BIB_FILE) : null,
                'bytes' => $exists ? filesize(BIB_FILE) : 0,
                'lastModified' => $exists ? gmdate('Y-m-d\TH:i:s\Z', filemtime(BIB_FILE)) : null,
                'entriesWithLatexIssues' => $problems,
                'lastChange' => $lastChange[0] ?? null
            ]);
            break;

        case 'diff':
            $text = inputText($input, 'bibtex');
            if (trim($text) === '') {
                errorResponse('Provide a .bib file ("file" upload) or its text ("bibtex")');
            }
            jsonResponse(diffBib(readBibFile(), BibTeXParser::parse($text)));
            break;

        case 'export_subset':
            $keys = $input['keys'] ?? [];
            if (is_string($keys)) {
                $keys = preg_split('/[\s,]+/', $keys, -1, PREG_SPLIT_NO_EMPTY);
            }
            $aux = inputText($input, 'aux');
            if (trim($aux) !== '') {
                $fromAux = extractKeysFromAux($aux);
                // A pasted list of keys is accepted in place of an .aux file
                if (empty($fromAux) && !preg_match('/\\\\/', $aux)) {
                    $fromAux = preg_split('/[\s,]+/', $aux, -1, PREG_SPLIT_NO_EMPTY);
                }
                $keys = array_merge($keys, $fromAux);
            }
            $keys = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $keys)))));
            if (empty($keys)) {
                errorResponse('Provide citation keys ("keys") or an .aux file ("file" upload or "aux" text)');
            }
            $entries = readBibFile();
            $subset = [];
            $taken = [];
            $missing = [];
            $renamed = [];
            foreach ($keys as $key) {
                $hit = resolveKey($entries, $key);
                if ($hit === null) {
                    $missing[] = $key;
                    continue;
                }
                $entry = $entries[$hit['index']];
                if ($hit['via'] === 'alias') {
                    $renamed[] = ['cited' => $key, 'current' => $entry['citekey']];
                }
                if (!isset($taken[$entry['citekey']])) {
                    $taken[$entry['citekey']] = true;
                    $subset[] = $entry;
                }
            }
            jsonResponse([
                'requested' => count($keys),
                'found' => count($subset),
                'missing' => $missing,
                'renamed' => $renamed,
                'bibtex' => BibTeXParser::format($subset)
            ]);
            break;

        case 'changelog':
            $limit = max(1, min(2000, (int)($input['limit'] ?? 200)));
            jsonResponse(['records' => readChangeLog($limit, (string)($input['since'] ?? ''))]);
            break;

        case 'validate_entry':
            $entry = $input['entry'] ?? null;
            if (!is_array($entry) || !isset($entry['fields']) || !is_array($entry['fields'])) {
                errorResponse('Invalid entry data');
            }
            jsonResponse(['issues' => findLatexIssues($entry['fields'])]);
            break;

        case 'validate_bibtex':
            $entries = readBibFile();
            $errors = [];
            foreach ($entries as $entry) {
                $issues = findLatexIssues($entry['fields']);
                if (!empty($issues)) {
                    $errors[] = ['citekey' => $entry['citekey'], 'type' => $entry['type'], 'errors' => $issues];
                }
            }
            jsonResponse([
                'valid' => empty($errors),
                'errorCount' => array_sum(array_map(fn($e) => count($e['errors']), $errors)),
                'entriesWithErrors' => count($errors),
                'totalEntries' => count($entries),
                'errors' => $errors
            ]);
            break;
    }
}

/**
 * API Response helpers
 */
/**
 * Session Lock Functions
 * Ensures only one user can actively use the app at a time
 */

function getSessionLock(): ?array {
    if (!file_exists(SESSION_LOCK_FILE)) {
        return null;
    }
    $data = json_decode(file_get_contents(SESSION_LOCK_FILE), true);
    if (!$data || !isset($data['session_id']) || !isset($data['timestamp'])) {
        return null;
    }
    // Check if lock has expired
    if (time() - $data['timestamp'] > SESSION_LOCK_TIMEOUT) {
        @unlink(SESSION_LOCK_FILE);
        return null;
    }
    return $data;
}

function acquireSessionLock(string $sessionId): bool {
    $currentLock = getSessionLock();
    
    // No lock or same session - acquire/refresh
    if ($currentLock === null || $currentLock['session_id'] === $sessionId) {
        $data = [
            'session_id' => $sessionId,
            'timestamp' => time()
        ];
        return file_put_contents(SESSION_LOCK_FILE, json_encode($data)) !== false;
    }
    
    // Different session holds the lock
    return false;
}

function releaseSessionLock(string $sessionId): bool {
    $currentLock = getSessionLock();
    if ($currentLock === null) {
        return true; // Already released
    }
    if ($currentLock['session_id'] === $sessionId) {
        return @unlink(SESSION_LOCK_FILE);
    }
    return false; // Can't release someone else's lock
}

function checkSessionLock(string $sessionId): array {
    $currentLock = getSessionLock();
    
    if ($currentLock === null) {
        // No lock - acquire it
        acquireSessionLock($sessionId);
        return ['locked' => false];
    }
    
    if ($currentLock['session_id'] === $sessionId) {
        // Our lock - refresh it
        acquireSessionLock($sessionId);
        return ['locked' => false];
    }
    
    // Someone else's lock
    $remaining = SESSION_LOCK_TIMEOUT - (time() - $currentLock['timestamp']);
    return [
        'locked' => true,
        'minutes_remaining' => ceil($remaining / 60)
    ];
}

function jsonResponse(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

function errorResponse(string $message, int $status = 400): void {
    jsonResponse(['error' => $message], $status);
}

/**
 * Main API handler
 */
function handleRequest(): void {
    $method = $_SERVER['REQUEST_METHOD'];
    
    // Read-only API token (optional; see README). A valid token allows only download
    // and the read-only actions.
    $tokenAuth = authenticateToken();
    $GLOBALS['BIBLIO_TOKEN_AUTH'] = $tokenAuth;
    
    // Handle GET for download
    if ($method === 'GET' && isset($_GET['action']) && $_GET['action'] === 'download') {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="refs.bib"');
        if (file_exists(BIB_FILE)) {
            readfile(BIB_FILE);
        }
        exit;
    }
    
    // All other actions are POST
    if ($method !== 'POST') {
        errorResponse('Method not allowed', 405);
    }
    
    // Parse JSON body or form data
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    
    if (strpos($contentType, 'application/json') !== false) {
        $input = json_decode(file_get_contents('php://input'), true);
        if ($input === null) {
            errorResponse('Invalid JSON');
        }
    } elseif (strpos($contentType, 'multipart/form-data') !== false) {
        $input = $_POST;
    } else {
        $input = $_POST;
    }
    
    $action = $input['action'] ?? '';
    $sessionId = $input['session_id'] ?? '';
    
    // Actions that only read the database need no session and take no lock
    if (in_array($action, READ_ONLY_ACTIONS, true)) {
        try {
            handleReadOnlyAction($action, is_array($input) ? $input : []);
        } catch (Exception $e) {
            errorResponse($e->getMessage(), 500);
        }
        return;
    }
    
    // A token never authorizes a change
    if ($tokenAuth) {
        errorResponse('The API token is read-only', 403);
    }
    
    // Session management actions (don't require lock)
    if ($action === 'check_session') {
        if (!$sessionId) {
            errorResponse('Session ID required');
        }
        $lockStatus = checkSessionLock($sessionId);
        jsonResponse($lockStatus);
        return;
    }
    
    if ($action === 'release_session') {
        if (!$sessionId) {
            errorResponse('Session ID required');
        }
        releaseSessionLock($sessionId);
        jsonResponse(['success' => true]);
        return;
    }
    
    if ($action === 'force_unlock') {
        // Allow user to forcefully take over the lock
        // Useful for single-user scenarios where an old lock is stuck
        if (!$sessionId) {
            errorResponse('Session ID required');
        }
        @unlink(SESSION_LOCK_FILE);
        acquireSessionLock($sessionId);
        jsonResponse(['success' => true]);
        return;
    }
    
    // All other actions require a valid session
    if (!$sessionId) {
        errorResponse('Session ID required', 401);
    }
    
    $lockStatus = checkSessionLock($sessionId);
    if ($lockStatus['locked']) {
        jsonResponse([
            'error' => 'locked',
            'message' => 'Another session is currently using the application.',
            'minutes_remaining' => $lockStatus['minutes_remaining']
        ], 423);
        return;
    }
    
    try {
        switch ($action) {
            case 'list':
                $entries = readBibFile();
                jsonResponse(['entries' => $entries]);
                break;
                
            case 'save':
                $entry = $input['entry'] ?? null;
                if (!$entry || !isset($entry['type']) || !isset($entry['citekey'])) {
                    errorResponse('Invalid entry data');
                }
                
                $entries = readBibFile();
                
                // Clean title only if requested
                $shouldCleanTitle = $input['cleanTitle'] ?? false;
                if ($shouldCleanTitle && isset($entry['fields']['title'])) {
                    $entry['fields']['title'] = cleanTitle($entry['fields']['title']);
                }
                
                // Check if updating existing or adding new
                $existingIndex = findEntry($entries, $entry['citekey']);
                $originalCitekey = $input['originalCitekey'] ?? null;
                $changeAction = 'add';

                // Aliases (former keys) survive edits that do not mention them, such as a
                // refresh from the DOI. Only the entry form, which shows them, may remove them.
                $aliasesEdited = !empty($input['aliasesEdited']);
                $sourceIndex = findEntry($entries, $originalCitekey ?: $entry['citekey']);
                if (!$aliasesEdited && $sourceIndex !== null && !isset($entry['fields']['ids'])) {
                    $kept = getAliases($entries[$sourceIndex]);
                    if (!empty($kept)) {
                        $entry['fields']['ids'] = implode(', ', $kept);
                    }
                }
                $changeDetails = ['citekey' => $entry['citekey']];
                
                // A citekey may not collide with another entry's alias (former key)
                $aliasIndex = findEntryByAlias($entries, $entry['citekey']);
                if ($aliasIndex !== null && $entries[$aliasIndex]['citekey'] !== $originalCitekey
                        && $entries[$aliasIndex]['citekey'] !== $entry['citekey']) {
                    errorResponse('This citekey is a former key (alias) of ' . $entries[$aliasIndex]['citekey']);
                }
                
                if ($originalCitekey && $originalCitekey !== $entry['citekey']) {
                    // Renaming citekey - check new one doesn't exist
                    if ($existingIndex !== null) {
                        errorResponse('An entry with this citekey already exists');
                    }
                    // Remove old entry, keeping its key (and earlier keys) as aliases
                    $oldIndex = findEntry($entries, $originalCitekey);
                    $formerKeys = [$originalCitekey];
                    if ($oldIndex !== null) {
                        array_splice($entries, $oldIndex, 1);
                    }
                    addAliases($entry, $formerKeys);
                    $entries[] = $entry;
                    $changeAction = 'rename';
                    $changeDetails = ['citekey' => $entry['citekey'], 'oldCitekey' => $originalCitekey];
                } elseif ($existingIndex !== null) {
                    // Update existing
                    $before = normalizedEntryFields($entries[$existingIndex]);
                    $after = normalizedEntryFields($entry);
                    $changedFields = [];
                    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $name) {
                        if (($before[$name] ?? null) !== ($after[$name] ?? null)) {
                            $changedFields[] = $name;
                        }
                    }
                    $entries[$existingIndex] = $entry;
                    $changeAction = 'update';
                    $changeDetails['fields'] = $changedFields;
                } else {
                    // Check for duplicate DOI
                    if (isset($entry['fields']['doi'])) {
                        $doiIndex = findEntryByDoi($entries, $entry['fields']['doi']);
                        if ($doiIndex !== null) {
                            jsonResponse([
                                'warning' => 'An entry with this DOI already exists',
                                'existingCitekey' => $entries[$doiIndex]['citekey']
                            ]);
                            return;
                        }
                    }
                    // Add new
                    $entries[] = $entry;
                }
                
                writeBibFile($entries);
                if ($changeAction !== 'update' || !empty($changeDetails['fields'])) {
                    logChange($changeAction, $changeDetails);
                }
                jsonResponse(['success' => true, 'entry' => $entry, 'issues' => findLatexIssues($entry['fields'])]);
                break;
                
            case 'delete':
                $citekey = $input['citekey'] ?? '';
                if (!$citekey) {
                    errorResponse('Citekey required');
                }
                
                $entries = readBibFile();
                $index = findEntry($entries, $citekey);
                
                if ($index === null) {
                    errorResponse('Entry not found', 404);
                }
                
                array_splice($entries, $index, 1);
                writeBibFile($entries);
                logChange('delete', ['citekey' => $citekey]);
                jsonResponse(['success' => true]);
                break;
                
            case 'import':
                if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                    errorResponse('No file uploaded or upload error');
                }
                
                $uploadedContent = file_get_contents($_FILES['file']['tmp_name']);
                if ($uploadedContent === false) {
                    errorResponse('Failed to read uploaded file');
                }
                
                $importedEntries = BibTeXParser::parse($uploadedContent);
                $existingEntries = readBibFile();
                
                // Build lookups for existing entries
                $existingByKey = [];
                $existingByDoi = [];
                $existingByTitle = [];
                $existingByAlias = [];
                
                foreach ($existingEntries as $entry) {
                    $existingByKey[$entry['citekey']] = $entry;
                    foreach (getAliases($entry) as $alias) {
                        $existingByAlias[$alias] = $entry;
                    }
                    
                    // Index by DOI
                    if (!empty($entry['fields']['doi'])) {
                        $normalizedDoi = strtolower(trim($entry['fields']['doi']));
                        $normalizedDoi = preg_replace('/^https?:\/\/(dx\.)?doi\.org\//', '', $normalizedDoi);
                        $existingByDoi[$normalizedDoi] = $entry;
                    }
                    
                    // Index by normalized title
                    if (!empty($entry['fields']['title'])) {
                        $normalizedTitle = normalizeTitle($entry['fields']['title']);
                        if (strlen($normalizedTitle) > 10) {
                            $existingByTitle[$normalizedTitle] = $entry;
                        }
                    }
                }
                
                $results = [
                    'new' => [],
                    'duplicates' => [],
                    'conflicts' => [],
                    'contentDuplicates' => []  // Same content but different citekey
                ];
                
                foreach ($importedEntries as $imported) {
                    $key = $imported['citekey'];
                    $importedDoi = '';
                    $importedTitle = '';
                    
                    // Normalize imported DOI
                    if (!empty($imported['fields']['doi'])) {
                        $importedDoi = strtolower(trim($imported['fields']['doi']));
                        $importedDoi = preg_replace('/^https?:\/\/(dx\.)?doi\.org\//', '', $importedDoi);
                    }
                    
                    // Normalize imported title
                    if (!empty($imported['fields']['title'])) {
                        $importedTitle = normalizeTitle($imported['fields']['title']);
                    }
                    
                    // Check for content duplicates (same DOI or same title)
                    $existingMatch = null;
                    $matchType = '';
                    
                    if (!isset($existingByKey[$key]) && isset($existingByAlias[$key])) {
                        $existingMatch = $existingByAlias[$key];
                        $matchType = 'former key';
                    } elseif ($importedDoi && isset($existingByDoi[$importedDoi])) {
                        $existingMatch = $existingByDoi[$importedDoi];
                        $matchType = 'DOI';
                    } elseif ($importedTitle && strlen($importedTitle) > 10 && isset($existingByTitle[$importedTitle])) {
                        $existingMatch = $existingByTitle[$importedTitle];
                        $matchType = 'title';
                    }
                    
                    if ($existingMatch && $existingMatch['citekey'] !== $key) {
                        // Content duplicate with different citekey - skip it
                        $results['contentDuplicates'][] = [
                            'importedKey' => $key,
                            'existingKey' => $existingMatch['citekey'],
                            'matchType' => $matchType,
                            'title' => $imported['fields']['title'] ?? ''
                        ];
                        continue;
                    }
                    
                    if (!isset($existingByKey[$key])) {
                        // New entry
                        $results['new'][] = $imported;
                    } else {
                        // Check if exact duplicate or conflict
                        $existing = $existingByKey[$key];
                        if ($existing['type'] === $imported['type'] && 
                            $existing['fields'] == $imported['fields']) {
                            $results['duplicates'][] = $key;
                        } else {
                            $results['conflicts'][] = [
                                'citekey' => $key,
                                'existing' => $existing,
                                'imported' => $imported
                            ];
                        }
                    }
                }
                
                jsonResponse([
                    'preview' => true,
                    'newCount' => count($results['new']),
                    'duplicateCount' => count($results['duplicates']),
                    'conflictCount' => count($results['conflicts']),
                    'contentDuplicateCount' => count($results['contentDuplicates']),
                    'new' => $results['new'],
                    'conflicts' => $results['conflicts'],
                    'contentDuplicates' => $results['contentDuplicates']
                ]);
                break;
                
            case 'import_confirm':
                $newEntries = $input['entries'] ?? [];
                if (empty($newEntries)) {
                    errorResponse('No entries to import');
                }
                
                $existingEntries = readBibFile();
                
                // Clean titles for new entries
                foreach ($newEntries as &$entry) {
                    if (isset($entry['fields']['title'])) {
                        $entry['fields']['title'] = cleanTitle($entry['fields']['title']);
                    }
                }
                
                $merged = array_merge($existingEntries, $newEntries);
                writeBibFile($merged);
                logChange('import', ['count' => count($newEntries), 'citekeys' => array_slice(array_column($newEntries, 'citekey'), 0, 200)]);
                jsonResponse(['success' => true, 'importedCount' => count($newEntries)]);
                break;
                
            case 'generate_citekey':
                $fields = $input['fields'] ?? [];
                $editingCitekey = $input['editingCitekey'] ?? null;
                $citekey = generateCitekey($fields, $editingCitekey);
                jsonResponse(['citekey' => $citekey]);
                break;
                
            case 'clean_title':
                // Clean title for a single entry
                $citekey = $input['citekey'] ?? '';
                if (!$citekey) {
                    errorResponse('Citekey required');
                }
                
                $entries = readBibFile();
                $found = false;
                $changed = false;
                
                foreach ($entries as &$entry) {
                    if ($entry['citekey'] === $citekey) {
                        $found = true;
                        if (isset($entry['fields']['title'])) {
                            $original = $entry['fields']['title'];
                            $entry['fields']['title'] = cleanTitle($original);
                            $changed = ($entry['fields']['title'] !== $original);
                        }
                        break;
                    }
                }
                
                if (!$found) {
                    errorResponse('Entry not found: ' . $citekey);
                }
                
                if ($changed) {
                    writeBibFile($entries);
                    logChange('clean_title', ['citekey' => $citekey]);
                }
                
                jsonResponse(['success' => true, 'changed' => $changed]);
                break;
                
            case 'clean_all_titles':
                $entries = readBibFile();
                $cleaned = 0;
                
                foreach ($entries as &$entry) {
                    if (isset($entry['fields']['title'])) {
                        $original = $entry['fields']['title'];
                        $entry['fields']['title'] = cleanTitle($original);
                        if ($entry['fields']['title'] !== $original) {
                            $cleaned++;
                        }
                    }
                }
                
                writeBibFile($entries);
                if ($cleaned > 0) {
                    logChange('clean_all_titles', ['count' => $cleaned]);
                }
                jsonResponse(['success' => true, 'cleanedCount' => $cleaned, 'totalCount' => count($entries)]);
                break;
            
            case 'search_doi':
                $query = $input['query'] ?? '';
                $journal = $input['journal'] ?? '';
                $volume = $input['volume'] ?? '';
                $page = $input['page'] ?? '';
                
                if (!$query && !($journal && $volume && $page)) {
                    errorResponse('Search query or journal+volume+page required');
                }
                
                $context = stream_context_create([
                    'http' => [
                        'method' => 'GET',
                        'header' => "Accept: application/json\r\nUser-Agent: BibTeXManager/1.0 (mailto:user@example.com)\r\n",
                        'timeout' => 15
                    ]
                ]);
                
                $results = [];
                $seenDois = [];
                
                // Extract first page number
                $firstPage = $page;
                if (preg_match('/^(\d+)/', $page, $m)) {
                    $firstPage = $m[1];
                }
                
                // Try to construct DOI directly for known journal patterns
                $constructedDois = [];
                $journalLower = strtolower($journal);
                
                // APS journals - DOI pattern: 10.1103/{JournalCode}.{volume}.{page}
                $apsPatterns = [
                    'phys. rev. lett.' => 'PhysRevLett',
                    'physical review letters' => 'PhysRevLett',
                    'prl' => 'PhysRevLett',
                    'phys. rev. b' => 'PhysRevB',
                    'physical review b' => 'PhysRevB',
                    'prb' => 'PhysRevB',
                    'phys. rev. a' => 'PhysRevA',
                    'physical review a' => 'PhysRevA',
                    'pra' => 'PhysRevA',
                    'phys. rev. c' => 'PhysRevC',
                    'phys. rev. d' => 'PhysRevD',
                    'phys. rev. e' => 'PhysRevE',
                    'rev. mod. phys.' => 'RevModPhys',
                    'reviews of modern physics' => 'RevModPhys',
                ];
                
                foreach ($apsPatterns as $pattern => $code) {
                    if (strpos($journalLower, $pattern) !== false && $volume && $firstPage) {
                        $constructedDois[] = "10.1103/{$code}.{$volume}.{$firstPage}";
                        break;
                    }
                }
                
                // IOP journals - pattern: 10.1088/{issn}/{volume}/{issue}/{page}
                // Simpler pattern for older papers: 10.1088/0022-3719/{volume}/{issue}/{page}
                if (strpos($journalLower, 'j. phys. c') !== false || strpos($journalLower, 'journal of physics c') !== false) {
                    if ($volume && $firstPage) {
                        // Try common issue numbers
                        for ($issue = 1; $issue <= 24; $issue++) {
                            $constructedDois[] = "10.1088/0022-3719/{$volume}/{$issue}/{$firstPage}";
                        }
                    }
                }
                
                // Validate constructed DOIs by trying to fetch them
                foreach ($constructedDois as $doi) {
                    $checkUrl = "https://api.crossref.org/works/" . urlencode($doi);
                    $checkResponse = @file_get_contents($checkUrl, false, $context);
                    if ($checkResponse !== false) {
                        $checkData = json_decode($checkResponse, true);
                        if ($checkData && isset($checkData['message'])) {
                            $item = $checkData['message'];
                            $authorNames = [];
                            if (isset($item['author'])) {
                                foreach ($item['author'] as $a) {
                                    $family = $a['family'] ?? '';
                                    $given = $a['given'] ?? '';
                                    if ($family && $given) {
                                        $authorNames[] = $given . ' ' . $family;
                                    } elseif ($family) {
                                        $authorNames[] = $family;
                                    }
                                }
                            }
                            $seenDois[$doi] = true;
                            $results[] = [
                                'doi' => $doi,
                                'title' => ($item['title'][0] ?? 'No title'),
                                'authors' => implode(', ', $authorNames),
                                'year' => $item['published']['date-parts'][0][0] ?? $item['issued']['date-parts'][0][0] ?? '',
                                'journal' => $item['container-title'][0] ?? '',
                                'volume' => $item['volume'] ?? '',
                                'page' => $item['page'] ?? '',
                                'source' => 'Direct DOI'
                            ];
                            break; // Found valid DOI, stop checking
                        }
                    }
                }
                
                // Search CrossRef for DOIs matching the query
                if ($query) {
                    $url = 'https://api.crossref.org/works?' . http_build_query([
                        'query.bibliographic' => $query,
                        'rows' => 5
                    ]);
                
                $response = @file_get_contents($url, false, $context);
                if ($response !== false) {
                    $data = json_decode($response, true);
                    if ($data && isset($data['message']['items'])) {
                        foreach ($data['message']['items'] as $item) {
                            $doi = $item['DOI'] ?? '';
                            if (!$doi || isset($seenDois[$doi])) continue;
                            $seenDois[$doi] = true;
                            
                            $authorNames = [];
                            if (isset($item['author'])) {
                                foreach ($item['author'] as $a) {
                                    $family = $a['family'] ?? '';
                                    $given = $a['given'] ?? '';
                                    if ($family && $given) {
                                        $authorNames[] = $given . ' ' . $family;
                                    } elseif ($family) {
                                        $authorNames[] = $family;
                                    } elseif (isset($a['name'])) {
                                        $authorNames[] = $a['name'];
                                    }
                                }
                            }
                            $results[] = [
                                'doi' => $doi,
                                'title' => ($item['title'][0] ?? 'No title'),
                                'authors' => implode(', ', $authorNames),
                                'year' => $item['published']['date-parts'][0][0] ?? $item['issued']['date-parts'][0][0] ?? '',
                                'journal' => $item['container-title'][0] ?? '',
                                'volume' => $item['volume'] ?? '',
                                'page' => $item['page'] ?? '',
                                'source' => 'CrossRef'
                            ];
                        }
                    }
                }
                } // end if ($query)
                
                // If CrossRef found few/no results, also search OpenAlex (better coverage for older papers)
                if (count($results) < 3 && $query) {
                    $openAlexUrl = 'https://api.openalex.org/works?' . http_build_query([
                        'search' => $query,
                        'per_page' => 5,
                        'select' => 'doi,title,authorships,publication_year,primary_location,biblio'
                    ]);
                    
                    $oaResponse = @file_get_contents($openAlexUrl, false, $context);
                    if ($oaResponse !== false) {
                        $oaData = json_decode($oaResponse, true);
                        if ($oaData && isset($oaData['results'])) {
                            foreach ($oaData['results'] as $item) {
                                $doi = $item['doi'] ?? '';
                                // OpenAlex returns full URL, extract DOI
                                if ($doi && strpos($doi, 'doi.org/') !== false) {
                                    $doi = preg_replace('/^https?:\/\/doi\.org\//', '', $doi);
                                }
                                if (!$doi || isset($seenDois[$doi])) continue;
                                $seenDois[$doi] = true;
                                
                                $authorNames = [];
                                if (isset($item['authorships'])) {
                                    foreach ($item['authorships'] as $auth) {
                                        if (isset($auth['author']['display_name'])) {
                                            $authorNames[] = $auth['author']['display_name'];
                                        }
                                    }
                                }
                                
                                $journal = '';
                                if (isset($item['primary_location']['source']['display_name'])) {
                                    $journal = $item['primary_location']['source']['display_name'];
                                }
                                
                                $results[] = [
                                    'doi' => $doi,
                                    'title' => ($item['title'] ?? 'No title'),
                                    'authors' => implode(', ', $authorNames),
                                    'year' => $item['publication_year'] ?? '',
                                    'journal' => $journal,
                                    'volume' => $item['biblio']['volume'] ?? '',
                                    'page' => $item['biblio']['first_page'] ?? '',
                                    'source' => 'OpenAlex'
                                ];
                            }
                        }
                    }
                }
                
                if (count($results) === 0) {
                    errorResponse('No DOIs found in CrossRef or OpenAlex');
                }
                
                jsonResponse(['results' => $results]);
                break;
            
            case 'search_isbn':
                // Search for books using Google Books API
                $query = $input['query'] ?? '';
                $title = $input['title'] ?? '';
                $author = $input['author'] ?? '';
                $publisher = $input['publisher'] ?? '';
                $year = $input['year'] ?? '';
                
                if (!$query && !$title) {
                    errorResponse('Search query or title required');
                }
                
                $context = stream_context_create([
                    'http' => [
                        'method' => 'GET',
                        'header' => "Accept: application/json\r\nUser-Agent: BibTeXManager/1.0\r\n",
                        'timeout' => 15
                    ]
                ]);
                
                $results = [];
                
                // Build Google Books query
                $searchParts = [];
                if ($title) {
                    $searchParts[] = 'intitle:' . urlencode($title);
                }
                if ($author) {
                    // Extract first author's last name
                    $authorParts = preg_split('/\s+and\s+/i', $author);
                    if (!empty($authorParts[0])) {
                        $firstAuthor = trim($authorParts[0]);
                        if (strpos($firstAuthor, ',') !== false) {
                            $firstAuthor = trim(explode(',', $firstAuthor)[0]);
                        }
                        $searchParts[] = 'inauthor:' . urlencode($firstAuthor);
                    }
                }
                if ($publisher) {
                    $searchParts[] = 'inpublisher:' . urlencode($publisher);
                }
                
                $googleQuery = !empty($searchParts) ? implode('+', $searchParts) : urlencode($query);
                $googleUrl = "https://www.googleapis.com/books/v1/volumes?q={$googleQuery}&maxResults=10";
                
                $response = @file_get_contents($googleUrl, false, $context);
                if ($response !== false) {
                    $data = json_decode($response, true);
                    if ($data && isset($data['items'])) {
                        foreach ($data['items'] as $item) {
                            $info = $item['volumeInfo'] ?? [];
                            
                            // Extract ISBNs
                            $isbn10 = '';
                            $isbn13 = '';
                            if (isset($info['industryIdentifiers'])) {
                                foreach ($info['industryIdentifiers'] as $id) {
                                    if ($id['type'] === 'ISBN_10') {
                                        $isbn10 = $id['identifier'];
                                    } elseif ($id['type'] === 'ISBN_13') {
                                        $isbn13 = $id['identifier'];
                                    }
                                }
                            }
                            
                            // Skip entries without ISBN
                            if (!$isbn10 && !$isbn13) continue;
                            
                            // Extract authors
                            $authors = isset($info['authors']) ? implode(' and ', $info['authors']) : '';
                            
                            // Extract year from publishedDate
                            $pubYear = '';
                            if (isset($info['publishedDate'])) {
                                if (preg_match('/^(\d{4})/', $info['publishedDate'], $m)) {
                                    $pubYear = $m[1];
                                }
                            }
                            
                            $results[] = [
                                'isbn' => $isbn13 ?: $isbn10,
                                'isbn10' => $isbn10,
                                'isbn13' => $isbn13,
                                'title' => $info['title'] ?? 'No title',
                                'authors' => $authors,
                                'year' => $pubYear,
                                'publisher' => $info['publisher'] ?? '',
                                'source' => 'Google Books'
                            ];
                        }
                    }
                }
                
                // Also try Open Library
                $olQuery = urlencode($title ?: $query);
                // Timeout context for edition lookups (Open Library can be slow)
                $editionContext = stream_context_create([
                    'http' => [
                        'method' => 'GET',
                        'header' => "Accept: application/json\r\nUser-Agent: BibTeXManager/1.0\r\n",
                        'timeout' => 12
                    ]
                ]);
                
                $olUrl = "https://openlibrary.org/search.json?title={$olQuery}&limit=5";
                
                $olResponse = @file_get_contents($olUrl, false, $context);
                $editionLookups = 0; // Limit edition API calls (slow, ~10s each)
                $maxEditionLookups = 1;
                
                if ($olResponse !== false) {
                    $olData = json_decode($olResponse, true);
                    if ($olData && isset($olData['docs'])) {
                        foreach ($olData['docs'] as $doc) {
                            // Get ISBN - first try direct from search results
                            $isbn = '';
                            $isbn10 = '';
                            $isbn13 = '';
                            if (isset($doc['isbn']) && !empty($doc['isbn'])) {
                                // Prefer ISBN-13 (starts with 978 or 979)
                                foreach ($doc['isbn'] as $i) {
                                    if (strlen($i) === 13) {
                                        $isbn13 = $i;
                                        if (!$isbn) $isbn = $i;
                                    } elseif (strlen($i) === 10) {
                                        $isbn10 = $i;
                                        if (!$isbn) $isbn = $i;
                                    }
                                }
                            }
                            
                            // Track edition data for fallback
                            $editionAuthors = '';
                            $editionPublisher = '';
                            $editionYear = '';
                            
                            // If no ISBN in search results, try to fetch from editions endpoint (limited)
                            if (!$isbn && isset($doc['key']) && $editionLookups < $maxEditionLookups) {
                                $editionLookups++;
                                $workKey = $doc['key']; // e.g., /works/OL19605581W
                                $editionsUrl = "https://openlibrary.org{$workKey}/editions.json?limit=1";
                                $edResponse = @file_get_contents($editionsUrl, false, $editionContext);
                                if ($edResponse !== false) {
                                    $edData = json_decode($edResponse, true);
                                    if ($edData && isset($edData['entries'])) {
                                        foreach ($edData['entries'] as $edition) {
                                            // Check for ISBN-13 first
                                            if (isset($edition['isbn_13']) && !empty($edition['isbn_13'])) {
                                                $isbn13 = $edition['isbn_13'][0];
                                                $isbn = $isbn13;
                                            }
                                            // Check for ISBN-10
                                            if (isset($edition['isbn_10']) && !empty($edition['isbn_10'])) {
                                                $isbn10 = $edition['isbn_10'][0];
                                                if (!$isbn) $isbn = $isbn10;
                                            }
                                            
                                            // Extract contributors/editors (for edited volumes)
                                            if (isset($edition['contributions']) && !empty($edition['contributions'])) {
                                                $editionAuthors = implode(' and ', $edition['contributions']);
                                            }
                                            // Extract authors if available
                                            if (isset($edition['authors']) && !empty($edition['authors'])) {
                                                // Authors are references like {"key": "/authors/OL123A"}
                                                // Use by_statement as fallback
                                            }
                                            // Use by_statement as additional info (e.g., "edited by X and Y")
                                            if (!$editionAuthors && isset($edition['by_statement'])) {
                                                $byStmt = $edition['by_statement'];
                                                // Extract names from "edited by X and Y" or "by X"
                                                if (preg_match('/(?:edited\s+)?by\s+(.+?)\.?$/i', $byStmt, $m)) {
                                                    $editionAuthors = trim($m[1]);
                                                }
                                            }
                                            
                                            // Extract publisher
                                            if (isset($edition['publishers']) && !empty($edition['publishers'])) {
                                                $editionPublisher = $edition['publishers'][0];
                                            }
                                            
                                            // Extract year from publish_date
                                            if (isset($edition['publish_date'])) {
                                                if (preg_match('/(\d{4})/', $edition['publish_date'], $ym)) {
                                                    $editionYear = $ym[1];
                                                }
                                            }
                                            
                                            if ($isbn) break; // Found ISBN, stop looking
                                        }
                                    }
                                }
                            }
                            
                            if (!$isbn) continue;
                            
                            // Skip duplicates
                            $isDupe = false;
                            foreach ($results as $r) {
                                if ($r['isbn'] === $isbn || $r['isbn13'] === $isbn || $r['isbn10'] === $isbn) {
                                    $isDupe = true;
                                    break;
                                }
                            }
                            if ($isDupe) continue;
                            
                            // Get authors from search results, fallback to edition data
                            $authors = isset($doc['author_name']) ? implode(' and ', $doc['author_name']) : '';
                            if (!$authors && $editionAuthors) {
                                $authors = $editionAuthors;
                            }
                            
                            // Get year from search results, fallback to edition data
                            $pubYear = '';
                            if (isset($doc['publish_year']) && !empty($doc['publish_year'])) {
                                $pubYear = $doc['publish_year'][0];
                            } elseif (isset($doc['first_publish_year'])) {
                                $pubYear = $doc['first_publish_year'];
                            } elseif ($editionYear) {
                                $pubYear = $editionYear;
                            }
                            
                            // Get publisher from search results, fallback to edition data
                            $publisher = isset($doc['publisher']) ? $doc['publisher'][0] : '';
                            if (!$publisher && $editionPublisher) {
                                $publisher = $editionPublisher;
                            }
                            
                            $results[] = [
                                'isbn' => $isbn,
                                'isbn10' => $isbn10,
                                'isbn13' => $isbn13,
                                'title' => $doc['title'] ?? 'No title',
                                'authors' => $authors,
                                'year' => $pubYear,
                                'publisher' => $publisher,
                                'source' => 'Open Library'
                            ];
                        }
                    }
                }
                
                // Filter by year if provided and rank by title match
                if (count($results) > 0) {
                    $searchTitle = strtolower(preg_replace('/[^a-z0-9]+/', ' ', strtolower($title ?: $query)));
                    $yearNum = $year ? intval($year) : 0;
                    
                    usort($results, function($a, $b) use ($searchTitle, $yearNum) {
                        // Calculate title similarity
                        $aTitle = strtolower(preg_replace('/[^a-z0-9]+/', ' ', strtolower($a['title'])));
                        $bTitle = strtolower(preg_replace('/[^a-z0-9]+/', ' ', strtolower($b['title'])));
                        
                        $aTitleMatch = ($aTitle === $searchTitle) ? 2 : (strpos($aTitle, $searchTitle) !== false || strpos($searchTitle, $aTitle) !== false ? 1 : 0);
                        $bTitleMatch = ($bTitle === $searchTitle) ? 2 : (strpos($bTitle, $searchTitle) !== false || strpos($searchTitle, $bTitle) !== false ? 1 : 0);
                        
                        if ($aTitleMatch !== $bTitleMatch) {
                            return $bTitleMatch - $aTitleMatch; // Higher match first
                        }
                        
                        // Then by year proximity
                        if ($yearNum > 0) {
                            $aYear = intval($a['year']) ?: 0;
                            $bYear = intval($b['year']) ?: 0;
                            $aYearDiff = $aYear ? abs($aYear - $yearNum) : 100;
                            $bYearDiff = $bYear ? abs($bYear - $yearNum) : 100;
                            return $aYearDiff - $bYearDiff;
                        }
                        
                        return 0;
                    });
                }
                
                if (count($results) === 0) {
                    errorResponse('No ISBNs found in Google Books or Open Library');
                }
                
                jsonResponse(['results' => $results]);
                break;
            
            case 'lookup_doi':
                $doi = $input['doi'] ?? '';
                if (!$doi) {
                    errorResponse('DOI required');
                }
                
                // Clean DOI
                $doi = preg_replace('/^https?:\/\/(dx\.)?doi\.org\//', '', trim($doi));
                $doi = preg_replace('/[{}]/', '', $doi);
                
                // Determine if DataCite or CrossRef
                $useDataCite = preg_match('/^10\.(5281|48550|5072|7910|17632|6084|5067|5061)\//', $doi);
                $isArxiv = str_starts_with($doi, '10.48550/');
                
                $context = stream_context_create([
                    'http' => [
                        'method' => 'GET',
                        'header' => "Accept: application/json\r\nUser-Agent: BibTeXManager/1.0 (mailto:user@example.com)\r\n",
                        'timeout' => 15
                    ]
                ]);
                
                $work = null;
                
                if ($useDataCite) {
                    $url = "https://api.datacite.org/dois/" . urlencode($doi);
                    $response = @file_get_contents($url, false, $context);
                    if ($response === false) {
                        errorResponse('DataCite lookup failed');
                    }
                    $data = json_decode($response, true);
                    if (!$data || !isset($data['data']['attributes'])) {
                        errorResponse('Invalid DataCite response');
                    }
                    $attrs = $data['data']['attributes'];
                    
                    // Convert DataCite to common format
                    $work = [
                        'author' => [],
                        'title' => $attrs['titles'][0]['title'] ?? null,
                        'container-title' => $attrs['container']['title'] ?? null,
                        'year' => $attrs['publicationYear'] ?? null,
                        'publisher' => $attrs['publisher'] ?? null,
                        'arxivId' => null
                    ];
                    
                    if (isset($attrs['creators'])) {
                        foreach ($attrs['creators'] as $creator) {
                            if (isset($creator['familyName']) && isset($creator['givenName'])) {
                                $work['author'][] = ['family' => $creator['familyName'], 'given' => $creator['givenName']];
                            } elseif (isset($creator['name'])) {
                                $work['author'][] = ['name' => $creator['name']];
                            }
                        }
                    }
                    
                    if ($isArxiv && isset($attrs['identifiers'])) {
                        foreach ($attrs['identifiers'] as $id) {
                            if (($id['identifierType'] ?? '') === 'arXiv') {
                                $work['arxivId'] = $id['identifier'];
                                break;
                            }
                        }
                    }
                } else {
                    $url = "https://api.crossref.org/works/" . urlencode($doi);
                    $response = @file_get_contents($url, false, $context);
                    if ($response === false) {
                        errorResponse('CrossRef lookup failed');
                    }
                    $data = json_decode($response, true);
                    if (!$data || !isset($data['message'])) {
                        errorResponse('Invalid CrossRef response');
                    }
                    $msg = $data['message'];
                    
                    $work = [
                        'author' => $msg['author'] ?? [],
                        'editor' => $msg['editor'] ?? [],
                        'title' => $msg['title'][0] ?? null,
                        'short-container-title' => $msg['short-container-title'][0] ?? null,
                        'container-title' => $msg['container-title'][0] ?? null,
                        'year' => $msg['published']['date-parts'][0][0] ?? $msg['issued']['date-parts'][0][0] ?? null,
                        'volume' => $msg['volume'] ?? null,
                        'issue' => $msg['issue'] ?? null,
                        'page' => $msg['page'] ?? null,
                        'article-number' => $msg['article-number'] ?? null,
                        'ISSN' => $msg['ISSN'][0] ?? null,
                        'ISBN' => $msg['ISBN'][0] ?? null,
                        'publisher' => $msg['publisher'] ?? null,
                        'type' => $msg['type'] ?? null,
                        'edition' => $msg['edition-number'] ?? null
                    ];
                }
                
                jsonResponse([
                    'work' => $work,
                    'doi' => $doi,
                    'useDataCite' => $useDataCite,
                    'isArxiv' => $isArxiv
                ]);
                break;
            
            case 'lookup_isbn':
                $isbn = $input['isbn'] ?? '';
                if (!$isbn) {
                    errorResponse('ISBN required');
                }
                
                // Clean ISBN: remove hyphens, spaces, and any non-alphanumeric chars
                $isbn = preg_replace('/[^0-9Xx]/', '', $isbn);
                
                $context = stream_context_create([
                    'http' => [
                        'method' => 'GET',
                        'header' => "Accept: application/json\r\nUser-Agent: BibTeXManager/1.0 (mailto:user@example.com)\r\n",
                        'timeout' => 15
                    ]
                ]);
                
                $work = null;
                $cleanIsbn = $isbn;
                $foundDoi = null;
                $source = 'unknown';
                
                // Step 1: Try to find DOI for this ISBN via CrossRef
                $crossrefUrl = "https://api.crossref.org/works?query.bibliographic=" . urlencode($isbn) . "&filter=isbn:" . urlencode($isbn) . "&rows=1";
                $crossrefResponse = @file_get_contents($crossrefUrl, false, $context);
                
                if ($crossrefResponse !== false) {
                    $crossrefData = json_decode($crossrefResponse, true);
                    if ($crossrefData && isset($crossrefData['message']['items'][0])) {
                        $item = $crossrefData['message']['items'][0];
                        // Verify this result actually has our ISBN
                        $isbns = $item['ISBN'] ?? [];
                        $isbnMatch = false;
                        foreach ($isbns as $resultIsbn) {
                            $cleanResultIsbn = preg_replace('/[^0-9Xx]/', '', $resultIsbn);
                            if ($cleanResultIsbn === $isbn) {
                                $isbnMatch = true;
                                break;
                            }
                        }
                        if ($isbnMatch && isset($item['DOI'])) {
                            $foundDoi = $item['DOI'];
                        }
                    }
                }
                
                // Step 2: If DOI found, try publisher BibTeX first
                if ($foundDoi) {
                    $bibtex = null;
                    $bibtexSource = null;
                    
                    // Try Springer (10.1007/) - don't urlencode, API doesn't accept encoded slashes
                    if (strpos($foundDoi, '10.1007/') === 0) {
                        $url = "https://citation-needed.springer.com/v2/references/{$foundDoi}?format=bibtex";
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL => $url,
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 10,
                            CURLOPT_FOLLOWLOCATION => true,
                            CURLOPT_HTTPHEADER => [
                                'Accept: text/plain, */*',
                                'User-Agent: BibTeX-Manager/1.0'
                            ]
                        ]);
                        $response = curl_exec($ch);
                        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        
                        if ($httpCode === 200 && strpos($response, '@') === 0) {
                            $bibtex = $response;
                            $bibtexSource = 'springer';
                        }
                    }
                    
                    // Try Elsevier (10.1016/) - only for book chapters (B prefix)
                    // ScienceDirect citation export only works for B-prefix PIIs (book chapters)
                    // C-prefix (complete books) and article DOIs are not supported
                    if (!$bibtex && strpos($foundDoi, '10.1016/') === 0) {
                        $suffix = substr($foundDoi, 8);
                        // Only attempt for book chapters (B978-...)
                        if (preg_match('/^[Bb]\d/', $suffix)) {
                            // Book chapter: remove -, ., and ()
                            $pii = preg_replace('/[-().]+/', '', $suffix);
                            $pii = strtoupper(substr($pii, 0, 1)) . substr($pii, 1);
                            
                            $url = "https://www.sciencedirect.com/sdfe/arp/cite?pii={$pii}&format=text/x-bibtex&withabstract=true";
                            $ch = curl_init();
                            curl_setopt_array($ch, [
                                CURLOPT_URL => $url,
                                CURLOPT_RETURNTRANSFER => true,
                                CURLOPT_TIMEOUT => 10,
                                CURLOPT_FOLLOWLOCATION => true,
                                CURLOPT_HTTPHEADER => [
                                    'Accept: text/plain, */*',
                                    'User-Agent: BibTeX-Manager/1.0'
                                ]
                            ]);
                            $response = curl_exec($ch);
                            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                            
                            if ($httpCode === 200 && strpos($response, '@') === 0) {
                                $bibtex = $response;
                                $bibtexSource = 'elsevier';
                            }
                        }
                        // C-prefix (complete books) and article DOIs fall through to CrossRef
                    }
                    
                    // Parse publisher BibTeX if we got it
                    if ($bibtex) {
                        $parsedEntries = BibTeXParser::parse($bibtex);
                        if (!empty($parsedEntries)) {
                            $entry = $parsedEntries[0];
                            $fields = $entry['fields'];
                            
                            // Extract authors
                            $authors = [];
                            if (isset($fields['author'])) {
                                $authorParts = preg_split('/\s+and\s+/i', $fields['author']);
                                foreach ($authorParts as $author) {
                                    $authors[] = trim($author);
                                }
                            }
                            
                            // Get best ISBN
                            $bookIsbn = $fields['isbn'] ?? $isbn;
                            $cleanIsbn = preg_replace('/[^0-9Xx-]/', '', $bookIsbn);
                            
                            $work = [
                                'title' => $fields['title'] ?? null,
                                'author' => $authors,
                                'year' => $fields['year'] ?? null,
                                'publisher' => $fields['publisher'] ?? null,
                                'isbn' => $cleanIsbn,
                                'doi' => $foundDoi,
                                'pages' => $fields['pages'] ?? null,
                                'edition' => $fields['edition'] ?? null,
                                'editor' => $fields['editor'] ?? null,
                                'booktitle' => $fields['booktitle'] ?? null,
                                'series' => $fields['series'] ?? null
                            ];
                            $source = $bibtexSource;
                        }
                    }
                    
                    // If no publisher BibTeX, use CrossRef data directly
                    if (!$work && $crossrefResponse !== false) {
                        $crossrefData = json_decode($crossrefResponse, true);
                        if ($crossrefData && isset($crossrefData['message']['items'][0])) {
                            $item = $crossrefData['message']['items'][0];
                            
                            // Extract authors
                            $authors = [];
                            if (isset($item['author'])) {
                                foreach ($item['author'] as $a) {
                                    if (isset($a['family']) && isset($a['given'])) {
                                        $authors[] = $a['family'] . ', ' . $a['given'];
                                    } elseif (isset($a['family'])) {
                                        $authors[] = $a['family'];
                                    } elseif (isset($a['name'])) {
                                        $authors[] = $a['name'];
                                    }
                                }
                            }
                            
                            // Extract editors
                            $editors = [];
                            if (isset($item['editor'])) {
                                foreach ($item['editor'] as $e) {
                                    if (isset($e['family']) && isset($e['given'])) {
                                        $editors[] = $e['family'] . ', ' . $e['given'];
                                    } elseif (isset($e['family'])) {
                                        $editors[] = $e['family'];
                                    }
                                }
                            }
                            
                            // Get year
                            $year = null;
                            if (isset($item['published']['date-parts'][0][0])) {
                                $year = (string)$item['published']['date-parts'][0][0];
                            } elseif (isset($item['issued']['date-parts'][0][0])) {
                                $year = (string)$item['issued']['date-parts'][0][0];
                            }
                            
                            // Get best ISBN
                            $bookIsbn = $item['ISBN'][0] ?? $isbn;
                            $cleanIsbn = preg_replace('/[^0-9Xx-]/', '', $bookIsbn);
                            
                            $work = [
                                'title' => $item['title'][0] ?? null,
                                'author' => $authors,
                                'year' => $year,
                                'publisher' => $item['publisher'] ?? null,
                                'isbn' => $cleanIsbn,
                                'doi' => $foundDoi,
                                'pages' => $item['page'] ?? null,
                                'edition' => $item['edition-number'] ?? null,
                                'editor' => !empty($editors) ? implode(' and ', $editors) : null,
                                'booktitle' => $item['container-title'][0] ?? null,
                                'series' => $item['collection-title'][0] ?? null
                            ];
                            $source = 'crossref';
                        }
                    }
                }
                
                // Step 3: Fall back to Open Library if no DOI or DOI lookup failed
                if (!$work) {
                    $url = "https://openlibrary.org/api/books?bibkeys=ISBN:{$isbn}&format=json&jscmd=data";
                    $response = @file_get_contents($url, false, $context);
                    
                    if ($response !== false) {
                    $data = json_decode($response, true);
                    $key = "ISBN:{$isbn}";
                    
                    if ($data && isset($data[$key])) {
                        $book = $data[$key];
                        
                        // Extract authors
                        $authors = [];
                        if (isset($book['authors'])) {
                            foreach ($book['authors'] as $a) {
                                $authors[] = $a['name'] ?? '';
                            }
                        }
                        
                        // Extract year from publish_date (can be "2020", "January 2020", etc.)
                        $year = null;
                        if (isset($book['publish_date'])) {
                            if (preg_match('/\b(19|20)\d{2}\b/', $book['publish_date'], $matches)) {
                                $year = $matches[0];
                            }
                        }
                        
                        // Get ISBN-13 if available, else ISBN-10
                        $isbn13 = $book['identifiers']['isbn_13'][0] ?? null;
                        $isbn10 = $book['identifiers']['isbn_10'][0] ?? null;
                        $cleanIsbn = $isbn13 ?? $isbn10 ?? $isbn;
                        
                        $work = [
                            'title' => $book['title'] ?? null,
                            'author' => $authors,
                            'year' => $year,
                            'publisher' => isset($book['publishers'][0]) ? $book['publishers'][0]['name'] : null,
                            'isbn' => $cleanIsbn,
                            'pages' => $book['number_of_pages'] ?? null
                        ];
                        $source = 'openlibrary';
                    }
                }
                }
                
                // Fallback to Google Books API if Open Library didn't have it
                if (!$work) {
                    $googleUrl = "https://www.googleapis.com/books/v1/volumes?q=isbn:{$isbn}&maxResults=1";
                    $googleResponse = @file_get_contents($googleUrl, false, $context);
                    
                    if ($googleResponse !== false) {
                        $googleData = json_decode($googleResponse, true);
                        if ($googleData && isset($googleData['items'][0])) {
                            $info = $googleData['items'][0]['volumeInfo'] ?? [];
                            
                            // Extract ISBNs
                            $isbn10 = '';
                            $isbn13 = '';
                            if (isset($info['industryIdentifiers'])) {
                                foreach ($info['industryIdentifiers'] as $id) {
                                    if ($id['type'] === 'ISBN_10') {
                                        $isbn10 = $id['identifier'];
                                    } elseif ($id['type'] === 'ISBN_13') {
                                        $isbn13 = $id['identifier'];
                                    }
                                }
                            }
                            $cleanIsbn = $isbn13 ?: $isbn10 ?: $isbn;
                            
                            // Extract year from publishedDate
                            $year = null;
                            if (isset($info['publishedDate'])) {
                                if (preg_match('/^(\d{4})/', $info['publishedDate'], $m)) {
                                    $year = $m[1];
                                }
                            }
                            
                            $work = [
                                'title' => $info['title'] ?? null,
                                'author' => $info['authors'] ?? [],
                                'year' => $year,
                                'publisher' => $info['publisher'] ?? null,
                                'isbn' => $cleanIsbn,
                                'pages' => $info['pageCount'] ?? null
                            ];
                            $source = 'googlebooks';
                        }
                    }
                }
                
                if (!$work) {
                    errorResponse('ISBN not found via CrossRef, Open Library, or Google Books');
                }
                
                // Format ISBN with hyphens (basic formatting for ISBN-13)
                if (strlen($cleanIsbn) === 13) {
                    $cleanIsbn = substr($cleanIsbn, 0, 3) . '-' . 
                                 substr($cleanIsbn, 3, 1) . '-' . 
                                 substr($cleanIsbn, 4, 3) . '-' . 
                                 substr($cleanIsbn, 7, 5) . '-' . 
                                 substr($cleanIsbn, 12, 1);
                    $work['isbn'] = $cleanIsbn;
                }
                
                jsonResponse(['work' => $work, 'isbn' => $cleanIsbn, 'source' => $source, 'doi' => $foundDoi]);
                break;
            
            case 'deduplicate_rekey':
                // Regenerate all citekeys and remove duplicates
                $entries = readBibFile();
                $rekeyed = 0;
                $removedEntries = [];
                $rekeyLog = [];
                
                // Step 1: Generate new citekeys for all entries
                $rekeyedEntries = [];
                foreach ($entries as $entry) {
                    $oldKey = $entry['citekey'];
                    $newKey = generateCitekeyForEntry($entry);
                    
                    if ($newKey !== $oldKey) {
                        $rekeyed++;
                    }
                    
                    $rekeyedEntries[] = [
                        'entry' => $entry,
                        'oldKey' => $oldKey,
                        'newKey' => $newKey,
                        'hasDoi' => !empty($entry['fields']['doi']),
                        'hasIssn' => !empty($entry['fields']['issn']),
                        'fieldCount' => count($entry['fields'])
                    ];
                }
                
                // Step 2: Group by new citekey and resolve conflicts
                $keyGroups = [];
                foreach ($rekeyedEntries as $item) {
                    $key = $item['newKey'];
                    if (!isset($keyGroups[$key])) {
                        $keyGroups[$key] = [];
                    }
                    $keyGroups[$key][] = $item;
                }
                
                // Step 3: For each group, keep the best entry (one with DOI, most fields)
                $finalEntries = [];
                foreach ($keyGroups as $newKey => $group) {
                    if (count($group) === 1) {
                        // No conflict - just update citekey, keeping the old one as an alias
                        $item = $group[0];
                        $entry = $item['entry'];
                        $entry['citekey'] = $newKey;
                        addAliases($entry, [$item['oldKey']]);
                        if ($item['oldKey'] !== $newKey) {
                            $rekeyLog[] = ['oldCitekey' => $item['oldKey'], 'citekey' => $newKey];
                        }
                        $finalEntries[] = $entry;
                    } else {
                        // Conflict - sort by priority: hasDoi, hasIssn, fieldCount
                        usort($group, function($a, $b) {
                            // Prefer entries with DOI
                            if ($a['hasDoi'] !== $b['hasDoi']) {
                                return $b['hasDoi'] - $a['hasDoi'];
                            }
                            // Then prefer entries with ISSN
                            if ($a['hasIssn'] !== $b['hasIssn']) {
                                return $b['hasIssn'] - $a['hasIssn'];
                            }
                            // Then prefer entries with more fields
                            return $b['fieldCount'] - $a['fieldCount'];
                        });
                        
                        // Keep the first (best) entry
                        $best = $group[0];
                        $entry = $best['entry'];
                        $entry['citekey'] = $newKey;
                        // Keep every key in the group, and their aliases, as aliases of the survivor
                        $formerKeys = [];
                        foreach ($group as $member) {
                            $formerKeys[] = $member['oldKey'];
                            $formerKeys = array_merge($formerKeys, getAliases($member['entry']));
                            if ($member['oldKey'] !== $newKey) {
                                $rekeyLog[] = ['oldCitekey' => $member['oldKey'], 'citekey' => $newKey];
                            }
                        }
                        addAliases($entry, $formerKeys);
                        $finalEntries[] = $entry;
                        
                        // Record removed entries
                        for ($i = 1; $i < count($group); $i++) {
                            $removedEntries[] = [
                                'oldKey' => $group[$i]['oldKey'],
                                'newKey' => $newKey,
                                'hasDoi' => $group[$i]['hasDoi']
                            ];
                        }
                    }
                }
                
                // Write the deduplicated entries
                writeBibFile($finalEntries);
                logChange('deduplicate_rekey', [
                    'rekeyed' => $rekeyed,
                    'duplicatesRemoved' => count($removedEntries),
                    'renames' => array_slice($rekeyLog, 0, 500)
                ]);
                
                jsonResponse([
                    'rekeyed' => $rekeyed,
                    'duplicatesRemoved' => count($removedEntries),
                    'totalRemaining' => count($finalEntries),
                    'removedEntries' => $removedEntries
                ]);
                break;
            
            case 'fetch_publisher_bibtex':
                // Fetch BibTeX directly from publisher-specific APIs
                // This is a server-side proxy to avoid CORS issues
                $doi = $input['doi'] ?? '';
                if (empty($doi)) {
                    errorResponse('DOI is required');
                }
                
                $bibtex = null;
                $source = null;
                
                // Elsevier/ScienceDirect (DOIs starting with 10.1016/)
                // ScienceDirect citation export only works for B-prefix PIIs (book chapters)
                // C-prefix (complete books) and article DOIs are not supported
                if (strpos($doi, '10.1016/') === 0) {
                    $suffix = substr($doi, 8); // Remove "10.1016/"
                    // Only attempt for book chapters (B978-...)
                    if (preg_match('/^[Bb]\d/', $suffix)) {
                        // Book chapter: remove -, ., and ()
                        $pii = preg_replace('/[-().]+/', '', $suffix);
                        $pii = strtoupper(substr($pii, 0, 1)) . substr($pii, 1);
                        
                        $url = "https://www.sciencedirect.com/sdfe/arp/cite?pii={$pii}&format=text/x-bibtex&withabstract=true";
                        
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL => $url,
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 10,
                            CURLOPT_FOLLOWLOCATION => true,
                            CURLOPT_HTTPHEADER => [
                                'Accept: text/plain, */*',
                                'User-Agent: BibTeX-Manager/1.0'
                            ]
                        ]);
                        $response = curl_exec($ch);
                        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        
                        if ($httpCode === 200 && strpos($response, '@') === 0) {
                            $bibtex = $response;
                            $source = 'sciencedirect';
                        }
                    }
                    // C-prefix (complete books) and article DOIs are not supported by this API
                }
                
                // Springer (DOIs starting with 10.1007/)
                if (!$bibtex && strpos($doi, '10.1007/') === 0) {
                    // Try BibTeX first (don't urlencode - Springer API doesn't accept encoded slashes)
                    $url = "https://citation-needed.springer.com/v2/references/{$doi}?format=bibtex";
                    
                    $ch = curl_init();
                    curl_setopt_array($ch, [
                        CURLOPT_URL => $url,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 10,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_HTTPHEADER => [
                            'Accept: text/plain, */*',
                            'User-Agent: BibTeX-Manager/1.0'
                        ]
                    ]);
                    $response = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    
                    if ($httpCode === 200 && strpos($response, '@') === 0) {
                        $bibtex = $response;
                        $source = 'springer';
                    } else {
                        // BibTeX not available, try RIS format (refman with citation flavour includes abstract)
                        $risUrl = "https://citation-needed.springer.com/v2/references/{$doi}?format=refman&flavour=citation";
                        
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL => $risUrl,
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 10,
                            CURLOPT_FOLLOWLOCATION => true,
                            CURLOPT_HTTPHEADER => [
                                'Accept: text/plain, */*',
                                'User-Agent: BibTeX-Manager/1.0'
                            ]
                        ]);
                        $risResponse = curl_exec($ch);
                        $risHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        
                        if ($risHttpCode === 200 && preg_match('/^TY\s+-/', $risResponse)) {
                            // Convert RIS to BibTeX
                            $convertedBibtex = RisParser::toBibtex($risResponse);
                            if ($convertedBibtex) {
                                $bibtex = $convertedBibtex;
                                $source = 'springer-ris';
                            }
                        }
                    }
                }
                
                // Nature (DOIs starting with 10.1038/)
                if (!$bibtex && strpos($doi, '10.1038/') === 0) {
                    // Try BibTeX first (don't urlencode - Springer API doesn't accept encoded slashes)
                    $url = "https://citation-needed.springer.com/v2/references/{$doi}?format=bibtex";
                    
                    $ch = curl_init();
                    curl_setopt_array($ch, [
                        CURLOPT_URL => $url,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 10,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_HTTPHEADER => [
                            'Accept: text/plain, */*',
                            'User-Agent: BibTeX-Manager/1.0'
                        ]
                    ]);
                    $response = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    
                    if ($httpCode === 200 && strpos($response, '@') === 0) {
                        $bibtex = $response;
                        $source = 'springer';
                    } else {
                        // BibTeX not available, try RIS format (refman with citation flavour includes abstract)
                        $risUrl = "https://citation-needed.springer.com/v2/references/{$doi}?format=refman&flavour=citation";
                        
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL => $risUrl,
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 10,
                            CURLOPT_FOLLOWLOCATION => true,
                            CURLOPT_HTTPHEADER => [
                                'Accept: text/plain, */*',
                                'User-Agent: BibTeX-Manager/1.0'
                            ]
                        ]);
                        $risResponse = curl_exec($ch);
                        $risHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        
                        if ($risHttpCode === 200 && preg_match('/^TY\s+-/', $risResponse)) {
                            // Convert RIS to BibTeX
                            $convertedBibtex = RisParser::toBibtex($risResponse);
                            if ($convertedBibtex) {
                                $bibtex = $convertedBibtex;
                                $source = 'springer-ris';
                            }
                        }
                    }
                }
                
                // Universal fallback: DOI content negotiation
                // This works for most DOIs and handles cases where publisher-specific APIs fail
                if (!$bibtex) {
                    // Try BibTeX first via DOI content negotiation
                    $doiUrl = "https://doi.org/" . urlencode($doi);
                    
                    $ch = curl_init();
                    curl_setopt_array($ch, [
                        CURLOPT_URL => $doiUrl,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 10,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_HTTPHEADER => [
                            'Accept: application/x-bibtex',
                            'User-Agent: BibTeX-Manager/1.0'
                        ]
                    ]);
                    $response = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    
                    if ($httpCode === 200 && strpos(trim($response), '@') === 0) {
                        $bibtex = $response;
                        $source = 'doi-content-negotiation';
                    } else {
                        // Try RIS via DOI content negotiation as last resort
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL => $doiUrl,
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 10,
                            CURLOPT_FOLLOWLOCATION => true,
                            CURLOPT_HTTPHEADER => [
                                'Accept: application/x-research-info-systems',
                                'User-Agent: BibTeX-Manager/1.0'
                            ]
                        ]);
                        $risResponse = curl_exec($ch);
                        $risHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        
                        if ($risHttpCode === 200 && preg_match('/^TY\s+-/', trim($risResponse))) {
                            $convertedBibtex = RisParser::toBibtex($risResponse);
                            if ($convertedBibtex) {
                                $bibtex = $convertedBibtex;
                                $source = 'doi-ris';
                            }
                        }
                    }
                }
                
                if ($bibtex) {
                    jsonResponse(['bibtex' => $bibtex, 'source' => $source]);
                } else {
                    jsonResponse(['bibtex' => null, 'source' => null]);
                }
                break;
            
            case 'fix_bibtex_errors':
                // Apply specified field corrections (for example, the fixes that
                // validate_entry or validate_bibtex suggest)
                $fixes = $input['fixes'] ?? [];
                if (empty($fixes)) {
                    errorResponse('No fixes specified');
                }
                
                $entries = readBibFile();
                $fixedCount = 0;
                $fixedKeys = [];
                
                foreach ($fixes as $fix) {
                    $citekey = $fix['citekey'] ?? '';
                    $field = $fix['field'] ?? '';
                    $newValue = $fix['value'] ?? '';
                    
                    if (empty($citekey) || empty($field)) continue;
                    
                    foreach ($entries as &$entry) {
                        if ($entry['citekey'] === $citekey && isset($entry['fields'][$field])) {
                            $entry['fields'][$field] = $newValue;
                            $fixedCount++;
                            $fixedKeys[$citekey] = true;
                            break;
                        }
                    }
                    unset($entry);
                }
                
                if ($fixedCount > 0) {
                    writeBibFile($entries);
                    logChange('fix_latex', ['count' => $fixedCount, 'citekeys' => array_slice(array_keys($fixedKeys), 0, 200)]);
                }
                
                jsonResponse([
                    'fixed' => $fixedCount,
                    'message' => "Fixed {$fixedCount} error(s)"
                ]);
                break;
                
            default:
                errorResponse('Unknown action');
        }
    } catch (Exception $e) {
        errorResponse($e->getMessage(), 500);
    }
}

// Run the API
handleRequest();
