## PDF Formatting Guide for Question Import (`manage_units_questions.php`)

This guide explains **how to format your exam PDFs** so that the importer in `manage_units_questions.php` can correctly detect and create questions automatically.

The parser is text–based (no images). It looks for **numbered questions**, **roman–numeral sub‑questions**, and **key phrases** like “Words Meaning” or “Translate into Urdu”.

---

## 1. General Rules

- **Export as text–based PDF**  
  - Use Word/Google Docs and export as PDF.  
  - Do **not** scan paper as image; the text must be selectable.

- **Use clear question numbers** (for main questions):  
  - Any of these formats are supported at the start of a line:  
    - `Q.NO. 1`  
    - `Q. NO. 1`  
    - `Q NO. 1`  
    - `Q 1.`  
    - `Q. 1`  
    - `1.`  
  - There should be at least one space after the marker:
    - ✅ `Q.NO. 1 Answer the following short questions.`  
    - ❌ `Q.NO.1Answer the following...` (no space)

- **Keep headings and questions separated by line breaks**  
  - Put any section heading on its own line.  
  - Start the actual questions or roman numerals on the **next line**.

Example:

```text
Q.NO. 1 Answer the following short questions.
i) What is the name of your country?
ii) What is the capital of Pakistan?
```

---

## 2. MCQs

The parser treats a block as **MCQS** when the first line is the question and the **following lines** are options like `a)`, `(a)`, `A.`, `1.` etc.

### Recommended format

```text
Q.NO. 1 Choose the correct option.
i) The capital of Pakistan is:
(a) Lahore
(b) Karachi
(c) Islamabad
(d) Quetta
Ans: c
```

Rules:

- First line inside the block is the **question sentence**.
- Each option must be on its own line and start with one of:
  - `(a)`, `(b)`, `(c)`, `(d)`  
  - `a)`, `b)`, `c)`, `d)`  
  - `A.`, `B.`, `C.`, `D.`
- Optional: add correct answer in the same block:
  - `Ans: c` or `Ans - c` → importer stores answer key `"C"`.

---

## 3. Short Questions with Roman Numerals

When a main question has many small parts, use **roman numerals** (`i)`, `ii)`, `iii)`, …) for each sub-question. The parser splits each `i)`, `ii)` into a **separate question**.

### Recommended format

```text
Q.NO. 2 Answer the following short questions.
i) What is the name of the capital city of Pakistan?
ii) What are the two colours of the Pakistani flag?
iii) Write four sentences on the topic "My city".
iv) Write a few sentences on how you celebrate Independence Day.
```

Rules:

- Sub-questions must contain `i)`, `ii)`, `iii)` etc.  
  - They can be on separate lines (recommended) or multiple in one line:

```text
i) First question text here. ii) Second question text here. iii) Third question...
```

- These are normally stored as **Short** type unless other patterns (blanks, true/false, etc.) change the type.

---

## 4. Fill in the Blanks

To detect **Blanks**, the text should contain underline markers or `[BLANK]`.

### Recommended format

```text
Q.NO. 3 Fill in the blanks.
i) Pakistan is my dear ________.
ii) The capital city of Pakistan is ________.
```

or

```text
i) Pakistan is my dear [BLANK].
```

Rules:

- Use `____` (3 or more underscores) or `[BLANK]` for each blank.  
  → The importer sets type to **Blanks**.

---

## 5. True / False

If a sub-question contains “True / False” or `T/F`, it is imported as **True False** type.

### Recommended format

```text
Q.NO. 4 Write T for True and F for False.
i) Islamabad is the capital of Pakistan. (True / False)
ii) Lahore is the capital of Pakistan. (True / False)
```

or

```text
i) Islamabad is the capital of Pakistan. (T/F)
```

---

## 6. Words & Meanings

There are two supported patterns:

### 6.1 Heading + roman numerals (preferred)

```text
Q.NO. 2 Words Meaning
i) Homeland
ii) Beloved
iii) Plain
```

- Heading line must contain something like **“Words Meaning”**, **“Words Meanings”** or **“Words & Meanings”**.
- Each word under that heading becomes a separate **Words Meaning** question.

### 6.2 Inline list after heading

```text
Q.NO. 2 Words Meaning Homeland Beloved Plain
```

- The parser looks for the last “Words Meaning(s)” phrase and then splits the remaining text into individual tokens **with at least 3 letters**.
- Avoid extra noise words on that same line; keep it mostly the vocabulary words.

---

## 7. Translation / Paragraph Questions

If the main heading mentions translation or paragraph, sub-questions are treated as **Paragraph** type.

### Recommended heading lines

Any of these in the heading or block:

- `Q.NO. 3 Translate into Urdu the following paragraph.`
- `Q.NO. 3 Translate into Urdu OR Re-write into simple English the following paragraph.`
- Contains phrases like:
  - `translate into urdu`
  - `re-write into simple english`
  - `following paragraph`
  - `read the paragraph/passage`

Example:

```text
Q.NO. 3 Translate into Urdu OR Re-write into simple English the following paragraph.
i) Pakistan is my dear homeland. My country is very beautiful...
```

Or for comprehension:

```text
Q.NO. 4 Read the following paragraph and answer the questions.
i) Paragraph text here...
```

Long blocks (more than ~200 characters, or multiple sentences) with these phrases are imported as **Paragraph** or **Reading Comprehensions Paragraph**.

---

## 8. Essay / Long Writing

If the text contains words like `essay` or `write a short note`, it is imported as **Essay**.

Example:

```text
Q.NO. 5 Write an essay on "My School".
```

---

## 9. What the Parser Skips

- Pure headings with **no question mark, no blanks, no roman numerals** are skipped as titles.
- Long tables or decorative text without the markers above will be ignored.

---

## 10. Recommended Structure for a Full Paper PDF

You can combine all these patterns in one paper. A simple template:

```text
School Name
Class: 2nd   Subject: English (Iqbal)   Time: 1 Hour   Term: Monthly

Q.NO. 1 Answer the following short questions.
i) ...
ii) ...

Q.NO. 2 Words Meaning
i) ...
ii) ...

Q.NO. 3 Translate into Urdu OR Re-write into simple English the following paragraph.
i) Paragraph text...

Q.NO. 4 Write the missing letters.
i) Count ____ y
ii) Gr ____ ssy
```

As long as you follow the markers above, the importer will:

- Split each roman–numeral sub-question,
- Detect MCQs, Blanks, True/False, Words Meaning, Paragraph/Translation, Essay,
- And create properly typed questions inside PaperMaker.

