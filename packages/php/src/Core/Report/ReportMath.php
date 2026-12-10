<?php

namespace Plinth\DeckCore\Core\Report;

/** Evaluates the restricted arithmetic expressions used by derived report metrics. */
class ReportMath
{
    private $tokens = [];
    private $position = 0;
    private $row = [];
    private $nullOperation = false;

    public static function references($expression)
    {
        $expression = str_replace('%', '', (string)$expression);
        preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', $expression, $matches);
        $refs = [];
        foreach ($matches[0] as $field) {
            if (is_numeric($field) || isset($refs[$field])) {
                continue;
            }
            $refs[$field] = $field;
        }
        return array_values($refs);
    }

    public static function calculate($expression, array $row)
    {
        $parser = new self($expression, $row);
        $value = $parser->parseExpression();
        // 旧公式在空值运算处终止；继续解析仅用于消费 token，后续常数不得恢复未成熟指标。
        return $parser->nullOperation ? null : $value;
    }

    public function __construct($expression, array $row)
    {
        $this->tokens = $this->tokenize(str_replace('%', '', (string)$expression));
        $this->row = $row;
    }

    private function tokenize($expression)
    {
        $tokens = [];
        $length = strlen($expression);
        $offset = 0;
        while ($offset < $length) {
            $char = $expression[$offset];
            if (ctype_space($char)) {
                $offset++;
                continue;
            }
            if (strpos('+-*/()', $char) !== false) {
                $tokens[] = ['type' => $char, 'value' => $char];
                $offset++;
                continue;
            }
            if (ctype_digit($char) || $char === '.') {
                $start = $offset;
                $offset++;
                while ($offset < $length && (ctype_digit($expression[$offset]) || $expression[$offset] === '.')) {
                    $offset++;
                }
                $tokens[] = ['type' => 'number', 'value' => substr($expression, $start, $offset - $start)];
                continue;
            }
            if (ctype_alpha($char) || $char === '_') {
                $start = $offset;
                $offset++;
                while ($offset < $length && (ctype_alnum($expression[$offset]) || $expression[$offset] === '_')) {
                    $offset++;
                }
                $tokens[] = ['type' => 'field', 'value' => substr($expression, $start, $offset - $start)];
                continue;
            }
            $offset++;
        }
        return $tokens;
    }

    private function parseExpression()
    {
        $value = $this->parseTerm();
        while ($this->match('+') || $this->match('-')) {
            $operator = $this->previous()['type'];
            $right = $this->parseTerm();
            if ($value === null && $right === null) {
                $this->nullOperation = true;
                $value = null;
                continue;
            }
            $leftNumber = $value === null ? 0.0 : (float)$value;
            $rightNumber = $right === null ? 0.0 : (float)$right;
            $value = $operator === '+' ? $leftNumber + $rightNumber : $leftNumber - $rightNumber;
        }
        return $value;
    }

    private function parseTerm()
    {
        $value = $this->parseFactor();
        while ($this->match('*') || $this->match('/')) {
            $operator = $this->previous()['type'];
            $right = $this->parseFactor();
            if ($value === null || $right === null) {
                $this->nullOperation = true;
                $value = null;
                continue;
            }
            if ($operator === '*') {
                $value *= $right;
            } else {
                if (abs((float)$right) < 0.0000001) {
                    // Preserve the invalid operation for the entire expression so a
                    // following addition cannot turn the null into zero.
                    $this->nullOperation = true;
                    $value = null;
                } else {
                    $value = $value / $right;
                }
            }
        }
        return $value;
    }

    private function parseFactor()
    {
        if ($this->match('-')) {
            $value = $this->parseFactor();
            return $value === null ? null : -1 * $value;
        }
        if ($this->match('+')) {
            return $this->parseFactor();
        }
        if ($this->match('number')) {
            return (float)$this->previous()['value'];
        }
        if ($this->match('field')) {
            $field = $this->previous()['value'];
            return isset($this->row[$field]) && is_numeric($this->row[$field])
                ? (float)$this->row[$field]
                : null;
        }
        if ($this->match('(')) {
            $value = $this->parseExpression();
            $this->match(')');
            return $value;
        }
        return null;
    }

    private function match($type)
    {
        if ($this->check($type)) {
            $this->position++;
            return true;
        }
        return false;
    }

    private function check($type)
    {
        if ($this->position >= count($this->tokens)) {
            return false;
        }
        return $this->tokens[$this->position]['type'] === $type;
    }

    private function previous()
    {
        return $this->tokens[$this->position - 1];
    }
}
