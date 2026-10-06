<?php

namespace App\Services;

use PhpOffice\PhpWord\IOFactory;
use Smalot\PdfParser\Parser;

class DocumentParserService
{
    public function extractText(string $filePath, string $extension): string
    {
        if ($extension === 'docx') {
            return $this->readWord($filePath);
        } elseif ($extension === 'pdf') {
            return $this->readPdf($filePath);
        }
        
        throw new \Exception("Format file tidak didukung.");
    }

    private function readWord($filePath): string
    {
        $phpWord = IOFactory::load($filePath);
        $text = '';
        foreach ($phpWord->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                $text .= $this->extractElementText($element) . "\n";
            }
        }
        return $text;
    }

    private function extractElementText($element): string
    {
        // Early return for null or non-object elements
        if (!is_object($element)) {
            return '';
        }
        
        $text = '';
        
        try {
            // Handle TextRun elements
            if ($element instanceof \PhpOffice\PhpWord\Element\TextRun) {
                foreach ($element->getElements() as $childElement) {
                    $childText = $this->extractElementText($childElement);
                    $text .= is_string($childText) ? $childText : '';
                }
            }
            // Handle Text elements
            elseif ($element instanceof \PhpOffice\PhpWord\Element\Text) {
                $textObj = $element->getText();
                // If getText() returns a TextRun or other object, recursively extract
                if (is_object($textObj)) {
                    if ($textObj instanceof \PhpOffice\PhpWord\Element\TextRun) {
                        $text = $this->extractElementText($textObj);
                    } elseif (method_exists($textObj, '__toString')) {
                        $text = (string)$textObj;
                    }
                } else {
                    $text = is_string($textObj) ? $textObj : '';
                }
            }
            // Handle Link elements
            elseif ($element instanceof \PhpOffice\PhpWord\Element\Link) {
                $linkText = $element->getText();
                $text = is_string($linkText) ? $linkText : ($element->getTarget() ?? '');
            }
            // Handle Title elements
            elseif ($element instanceof \PhpOffice\PhpWord\Element\Title) {
                $titleText = $element->getText();
                $text = is_string($titleText) ? $titleText : '';
            }
            // Handle Table elements
            elseif ($element instanceof \PhpOffice\PhpWord\Element\Table) {
                foreach ($element->getRows() as $row) {
                    foreach ($row->getCells() as $cell) {
                        foreach ($cell->getElements() as $cellElement) {
                            $cellText = $this->extractElementText($cellElement);
                            $text .= is_string($cellText) ? $cellText : '';
                            $text .= ' ';
                        }
                        $text .= "\t";
                    }
                    $text .= "\n";
                }
            }
            // Handle ListItem elements
            elseif ($element instanceof \PhpOffice\PhpWord\Element\ListItem) {
                $listText = $element->getText();
                $text = is_string($listText) ? $listText : '';
            }
            // Fallback: try to get text if method exists
            elseif (method_exists($element, 'getText')) {
                $textObj = $element->getText();
                if (is_string($textObj)) {
                    $text = $textObj;
                } elseif (is_object($textObj)) {
                    // Recursively handle nested objects
                    if ($textObj instanceof \PhpOffice\PhpWord\Element\TextRun) {
                        $text = $this->extractElementText($textObj);
                    } elseif (method_exists($textObj, '__toString')) {
                        $text = (string)$textObj;
                    }
                }
            }
        } catch (\Exception $e) {
            // If anything goes wrong, return empty string
            return '';
        }
        
        // Final safety check: ensure we always return a string
        // If $text is somehow still an object, convert it to empty string
        if (!is_string($text)) {
            return '';
        }
        
        return $text;
    }

    private function readPdf($filePath): string
    {
        $parser = new Parser();
        $pdf = $parser->parseFile($filePath);
        return $pdf->getText();
    }
}