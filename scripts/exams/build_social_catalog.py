"""Regenerate reviewed social studies outlines for the existing #5329 catalog.

    python3 scripts/exams/build_social_catalog.py --fetch          # verify, no edits
    python3 scripts/exams/build_social_catalog.py --fetch --write  # review the diff in a PR

Source: https://www.curriculum.chc.edu.tw/years/115/schools (2026-12-12).
Each pair is a public school directory ID and its published 社會 PDF attachment ID.
Use --local DIR for saved pdftotext -raw files named SCHOOL-GRADE.raw.
No retrieval during build or page load. The only emitted data are textbook headings.
"""
import argparse
import json
import re
import subprocess
import time
import unicodedata
from collections import Counter, defaultdict
from pathlib import Path

OUTPUT = Path(__file__).resolve().parents[2] / "frontend/src/lib/socialCatalog.generated.js"
SOURCES = {
    7: [(2, 82406), (3, 88029), (5, 88163), (6, 92334), (7, 89637), (8, 90773),
        (53, 84037), (54, 87274), (66, 86877), (85, 89646), (86, 90637), (87, 85519),
        (99, 93295), (102, 88959), (107, 82331), (108, 93420)],
    8: [(2, 82407), (3, 88032), (4, 88050), (5, 88164), (6, 92345), (7, 91053),
        (8, 90775), (38, 88239), (39, 93059), (47, 89738), (53, 84038), (55, 90296),
        (66, 86878), (67, 85611), (75, 85843), (85, 89634), (86, 90638), (87, 85518),
        (99, 93296), (102, 88960)],
}
# Book order, not the order a school happened to teach history, geography and civics.
PART_LENGTHS = {(7, 1): (6, 6, 6), (7, 2): (6, 6, 6), (8, 1): (4, 2, 6, 6), (8, 2): (6, 6, 6)}
NUMBERS = "一二三四五六七八九"
HEADING = re.compile(
    r"第([一二三四五])篇([^篇]{1,16}?)(第[一二三四五六七八九]章|導言:)"
    r"([一-鿿、]{1,26}?)(?=[123]?[社地歷公][0-9a-zA-Z])"
)


def extract(text, grade):
    """One vote per school for each heading, even when it appears in multiple weekly rows."""
    text = re.sub(r"\s+", "", unicodedata.normalize("NFKC", text)).replace("台", "臺")
    sections = re.split(r"115學年度第([一二])學期[" + NUMBERS[grade-1] + str(grade) + r"]年級社會", text)
    votes = defaultdict(set)
    for term, body in zip(sections[1::2], sections[2::2]):
        semester = NUMBERS.index(term) + 1
        if "教材版本翰林" not in body[:480]:
            raise ValueError(f"unexpected textbook for grade {grade}, semester {semester}")
        for part, heading, number, title in HEADING.findall(body):
            if not re.fullmatch(r"[一-鿿]+(?:\([上中下]\))?", heading) or "章" in title:
                continue
            group = (semester, NUMBERS.index(part) + 1)
            index = 0 if number == "導言:" else NUMBERS.index(number[1]) + 1
            label = heading.replace("(", "（").replace(")", "）")
            votes[(*group, index)].add((label, title))
    # Some plans publish a term header and a blank table. Keep the school in the
    # denominator for that semester, without inventing lessons from the other one.
    if set(sections[1::2]) != {"一", "二"}:
        raise ValueError(f"incomplete plan or wrong year/grade for grade {grade}")
    return votes


def outlines(grade, plans):
    count = len(plans)
    if count < 5:
        raise ValueError("need at least five distinct schools")
    tally = defaultdict(Counter)
    for text in plans.values():
        for key, candidates in extract(text, grade).items():
            # A page break can truncate the same title in just one of its occurrences.
            complete = [c for c in candidates if not any(c != other and c[0] == other[0]
                                                         and other[1].startswith(c[1]) for other in candidates)]
            if len(complete) == 1:
                tally[key].update(complete)
    result = []
    for semester in (1, 2):
        parts = []
        for part, length in enumerate(PART_LENGTHS[grade, semester], 1):
            first = 0 if (grade, semester, part) == (7, 1, 2) else 1
            label, titles = None, []
            for index in range(first, length + 1):
                top = tally.pop((semester, part, index), Counter()).most_common(1)
                if not top or top[0][1] * 5 < count * 4:
                    raise ValueError(f"insufficient agreement for {grade}/{semester}/{part}/{index}")
                (heading, title), _ = top[0]
                if label and heading != label:
                    raise ValueError("part name changed within a book")
                label = heading
                number = f"第{NUMBERS[index - 1]}章" if index else "導言"
                titles.append(f"{number} {title}")
            parts.append([f"第{NUMBERS[part - 1]}篇 {label}", titles])
        result.append(["Social", f"J{grade - 6}", semester, "翰林", parts])
    if any(sum(v.values()) * 5 >= count * 4 for v in tally.values()):
        raise ValueError("unexpected new chapter, review book structure")
    return result


def download(attachment):
    time.sleep(1)
    url = f"https://www.curriculum.chc.edu.tw/years/115/public-attachments/{attachment}"
    pdf = subprocess.check_output(["curl", "-fsS", "--max-time", "45", "--max-filesize", "12000000", url])
    if not pdf.startswith(b"%PDF"):
        raise ValueError(f"expected published PDF {attachment}")
    return subprocess.check_output(["pdftotext", "-raw", "-", "-"], input=pdf, timeout=30).decode()


def build(local=None):
    books = []
    for grade, sources in SOURCES.items():
        if any(len(set(ids)) != len(sources) for ids in zip(*sources)):
            raise ValueError("duplicate school or PDF")
        plans = {school: (local / f"{school}-{grade}.raw").read_text(encoding="utf8") if local else download(pdf)
                 for school, pdf in sources}
        books.extend(outlines(grade, plans))
    rows = [json.dumps(book, ensure_ascii=False) for book in books]
    return "// Generated by scripts/exams/build_social_catalog.py from public 115 school plans.\nexport default [\n  " + ",\n  ".join(rows) + ",\n];\n"


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--local", type=Path)
    mode.add_argument("--fetch", action="store_true")
    parser.add_argument("--write", action="store_true")
    args = parser.parse_args()
    result = build(args.local)
    if args.write:
        temp = OUTPUT.with_suffix(".tmp")
        temp.write_text(result, encoding="utf8")
        temp.replace(OUTPUT)
    elif not OUTPUT.exists() or OUTPUT.read_text(encoding="utf8") != result:
        raise SystemExit("Catalog has changed. Use --write and review the diff.")
