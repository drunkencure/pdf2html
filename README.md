# pdf2html

PDF를 **읽기 좋은 본문 HTML**로 바꾸는 PHP 라이브러리입니다. `pdftotext`처럼 줄마다 끊긴 글이 아니라, 글자 좌표를 분석해 원래 문서의 구조를 되살립니다.

Converts PDF documents into clean, semantic body HTML (paragraphs, headings, tables, figures, footnotes) using glyph coordinates. Rules are tuned for Korean documents.

## 되살리는 것

- 문단 합치기, 2단 편집, 제목(`h2`/`h3`), 굵은 글씨, 오른쪽 정렬
- 머리말·꼬리말·쪽 번호·워터마크 제거
- 각주·후주를 본문 번호와 양방향 링크로 연결
- 선으로 그린 표 → `<table>`(머리글, 칸 합치기, 쪽을 넘어 이어지는 표 합치기)
- 이미지와 도형으로 그린 그래프 → `<figure>`(JPEG를 data URI로 넣음), 캡션 → `<figcaption>`
- 선으로 그린 박스 → `<div class="c-framed-box">`
- 본문의 `http(s)` 주소 → 링크
- 줄이 바뀐 자리의 한글 띄어쓰기(MeCab이 있을 때)
- 글자 색, 기울임, 밑줄, 배경색, 명조/고딕 구분(아래 [글자 서식](#글자-서식) 참고)

## 요구 사항

| 필요한 것 | 버전 | 쓰임 |
|---|---|---|
| PHP | 8.3 이상 (`ext-dom`, `ext-mbstring`) | `proc_open`이 `disable_functions`에 막혀 있으면 안 됩니다 |
| [Poppler](https://poppler.freedesktop.org/) `pdftohtml` | **22.02 이상** (24.02 권장) | 글자와 좌표 추출 (필수) |
| Poppler `pdftocairo` | 22.02 이상 (24.02 권장) | 표·박스·그림 찾기 (권장) |
| Poppler `pdftoppm` | 22.02 이상 (24.02 권장) | 그림을 이미지로 만들기, 화면에 없는 글 가려내기 (권장) |
| Poppler `pdffonts` | 22.02 이상 (24.02 권장) | 글꼴에 글자 정보가 없는 PDF 가려내기 (권장) |
| MeCab + 한국어 사전(mecab-ko-dic, UTF-8) | 0.996 | 줄바꿈 자리의 한글 띄어쓰기 판단 (선택). 아래 [MeCab](#mecab-선택) 참고 |

Poppler는 버전마다 XML·SVG 출력이 조금씩 달라 변환 결과도 달라질 수 있습니다. 24.02를 기준으로 만들었고 Ubuntu 22.04의 22.02에서도 확인했습니다. 22.05까지는 글자 크기의 소수점을 버리므로, 두 배로 확대해 한 번 더 읽어 크기를 되살립니다. 표·박스·그림·꼬리말·각주는 거의 같게 나오지만, 글꼴 이름과 띄어쓰기를 다르게 알려 주는 문서에서는 기울임, 명조체 표시, 띄어쓰기, 문단 나눔이 조금 달라질 수 있습니다. 22.02보다 낮은 버전은 동작을 보장하지 않습니다.

Poppler와 MeCab은 Composer로 설치되지 않으므로 서버에 따로 설치해야 합니다. Poppler 가운데 `pdftohtml`은 글자 좌표를 얻는 유일한 수단이라 반드시 필요하고, 나머지는 없으면 아래 기능만 빠집니다. Windows에서는 Poppler Windows 빌드가 필요합니다. 어떤 운영체제에서든 설치된 버전은 `pdftohtml -v`로 확인하세요.

| 없는 것 | 달라지는 점 |
|---|---|
| `pdftocairo` | 표·박스·그림, 밑줄·배경색과 일부 기울임, "출처" 항목 모으기, 화면에 안 보이는 글 가려내기가 빠집니다 |
| `pdftoppm` | 그림이 빠지고, 화면에 안 보이는 글 가운데 일부가 결과에 남을 수 있습니다 |
| `pdffonts` | 읽을 수 없는 글꼴 검사를 건너뜁니다 |
| MeCab | 줄이 바뀐 자리를 띄어서 잇습니다. PDF에 줄 끝 공백이 기록된 문서는 그 공백을 따릅니다 |

### 운영체제별 설치

**Linux**

```bash
# Ubuntu 22.04 (Poppler 22.02), Ubuntu 24.04 (Poppler 24.02) 이상
sudo apt install poppler-utils
```

Ubuntu 22.04나 Debian 12(Poppler 22.12, 직접 확인하지는 않음)의 기본 패키지로도 쓸 수 있지만, 24.02와 같은 결과가 필요하면 더 새로운 배포판을 쓰거나 Poppler를 소스에서 빌드하세요. Docker의 최소 이미지(Alpine, slim)에는 한글 글꼴이 없어서, 글꼴이 PDF에 들어 있지 않은 문서의 그림 속 한글이 깨질 수 있습니다. 한글 글꼴(예: `fonts-nanum`)을 설치하세요.

**macOS**

```bash
brew install poppler
```

Homebrew는 항상 최신 Poppler를 설치하므로 검증한 24.02보다 훨씬 새 버전일 수 있고, 그 경우 결과가 달라질 수 있습니다. PHP-FPM·Apache처럼 셸이 아닌 곳에서 실행하면 PATH에 Homebrew 경로가 없을 수 있으므로 실행 파일을 절대 경로로 넘기세요. Apple Silicon은 `/opt/homebrew/bin`, Intel은 `/usr/local/bin`입니다.

```php
$converter = new PdfConverter(
    pdftohtml: '/opt/homebrew/bin/pdftohtml',
    pdftocairo: '/opt/homebrew/bin/pdftocairo',
    pdftoppm: '/opt/homebrew/bin/pdftoppm',
    pdffonts: '/opt/homebrew/bin/pdffonts',
);
```

**Windows**

Poppler는 공식 Windows 배포판이 없어 커뮤니티가 빌드한 것(예: GitHub의 `oschwartz10612/poppler-windows` 릴리스)을 받아 압축을 풀고, `Library\bin` 폴더를 PATH에 넣거나 절대 경로로 넘깁니다. 경로는 `/`와 `\` 모두 쓸 수 있고, 확장자(`.exe`)는 생략해도 됩니다.

```php
$converter = new PdfConverter(
    pdftohtml: 'C:/poppler/Library/bin/pdftohtml.exe',
    pdftocairo: 'C:/poppler/Library/bin/pdftocairo.exe',
    pdftoppm: 'C:/poppler/Library/bin/pdftoppm.exe',
    pdffonts: 'C:/poppler/Library/bin/pdffonts.exe',
);
```

Windows에서 Poppler를 직접 설치하기 어렵거나 운영 환경이 Linux라면 WSL이나 Docker에서 Linux 환경으로 돌리는 편이 안전합니다. 변환만 Linux 서버에 두고 HTTP로 호출하는 방법도 있습니다.

Windows와 macOS는 코드가 그 운영체제에서 동작하도록 만들었지만(셸 없이 실행, `NUL` 장치, `.exe` 탐색) 아직 실제 환경에서 검증하지 못했습니다. 문제가 있으면 이슈로 알려 주세요.

### MeCab (선택)

MeCab은 PDF에서 줄이 바뀌며 갈라진 한글 낱말을 다시 붙일지 판단하는 데만 씁니다. 없어도 변환은 되고, 줄바꿈 자리를 띄어서 이어 붙입니다. PDF에 줄 끝 공백이 기록된 문서는 MeCab이 있어도 그 공백을 먼저 따릅니다.

**한국어 사전이 반드시 필요합니다.** 일본어 사전(ipadic) 등으로 동작하는 MeCab이 설치되어 있으면 라이브러리는 그 MeCab을 그대로 쓰므로 판단이 틀릴 수 있습니다. 오류가 나지 않아 알아차리기 어렵습니다. 아래를 확인하세요.

```bash
mecab -v            # 예: mecab of 0.996/ko-0.9.2
mecab -D            # charset이 UTF-8인 mecab-ko-dic의 sys.dic이어야 합니다
echo "아버지가방에들어가신다" | mecab
```

- 배포판 패키지(`apt install mecab`)에는 보통 한국어 사전이 없습니다. [mecab-ko](https://bitbucket.org/eunjeon/mecab-ko)와 [mecab-ko-dic](https://bitbucket.org/eunjeon/mecab-ko-dic)(은전한닢 프로젝트)을 소스에서 빌드해 설치하는 방법이 일반적입니다. 설치 절차는 각 저장소의 안내를 따르세요.
- 사전이 MeCab의 기본 사전(`mecabrc`의 `dicdir`)으로 잡혀 있지 않으면 사전 폴더를 `-d`로 넘기세요.
- 사전 문자 집합은 UTF-8이어야 합니다.
- 실행 파일 이름이 `mecab`이 아니거나 PATH에 없으면 `HangulBoundaryJudge`의 첫 인자로 경로를 주세요. Windows에서는 `C:/mecab/bin/mecab.exe`처럼 씁니다. Windows용 mecab-ko 빌드와 인코딩은 검증하지 못했습니다.

```php
use Drunkencure\Pdf2Html\HangulBoundaryJudge;

$judge = new HangulBoundaryJudge('/usr/local/bin/mecab', ['-d', '/usr/local/lib/mecab/dic/mecab-ko-dic']);
$converter = new PdfConverter(boundary_judge: $judge);

// MeCab을 쓰지 않으려면
$converter = new PdfConverter(boundary_judge: null);
```

## 설치

```bash
composer require drunkencure/pdf2html
```

## 사용법

```php
use Drunkencure\Pdf2Html\PdfConverter;

$html = (new PdfConverter)->convert('/path/to/document.pdf');

// 파일 대신 내용을 넘길 수도 있습니다.
$html = (new PdfConverter)->convertContent($pdf_bytes);
```

실행 파일 경로, MeCab 인자, 로거, 작업 폴더 위치를 바꿀 수 있습니다.

```php
use Drunkencure\Pdf2Html\HangulBoundaryJudge;
use Drunkencure\Pdf2Html\PdfConverter;

$converter = new PdfConverter(
    pdftohtml: '/usr/bin/pdftohtml',
    pdftocairo: '/usr/bin/pdftocairo',   // null이면 표·박스·그림을 찾지 않음
    pdftoppm: '/usr/bin/pdftoppm',       // null이면 그림을 넣지 않음
    pdffonts: '/usr/bin/pdffonts',       // null이면 글자 정보 없는 글꼴 검사를 하지 않음
    boundary_judge: new HangulBoundaryJudge('mecab', ['-d', '/path/to/mecab-ko-dic']), // null이면 쓰지 않음
    logger: $psr_logger,                 // 그림이 용량 상한을 넘어 빠지면 경고, 변환마다 단계별 시간을 debug로 남김
    temp_dir: '/var/tmp',                // 작업 폴더를 만들 곳. 변환 후 지움
    image_size_limit: 800_000,           // 그림 하나의 상한(data URI 글자 수). 넘으면 해상도를 낮춤
    total_image_size_limit: 6_000_000,   // 문서 전체 그림의 상한. 넘으면 해상도를 낮추고 그래도 넘으면 큰 그림부터 뺌
    workers: 4,                          // 쪽 SVG와 그림을 동시에 만들 Poppler 프로세스 수. 기본 1(하나씩)
    renumber_footnotes: true,            // 각주·후주 표시(*, †, i 등)를 본문에 나오는 순서의 숫자로 바꿈. 짝을 못 찾은 각주는 원래대로. 기본 false
);
```

### 글자 서식

아래 서식은 따로 설정하지 않아도 항상 옮깁니다. `pdftocairo`를 끄면(`null`) pdftocairo가 필요한 서식은 빠집니다.

| 서식 | HTML | 필요한 도구 |
|---|---|---|
| 글자 색 | `<span style="color: #c00000">` | pdftohtml |
| 명조/고딕 | `<div style="font-family: serif">`, `<span style="font-family: sans-serif">` | pdftohtml |
| 기울임 | `<em>` | pdftohtml. 기울임 글꼴이 없는 글꼴(대부분의 한글 글꼴)은 pdftocairo |
| 밑줄 | `<u>` | pdftocairo |
| 배경색 | `<span style="background-color: #ffff00">` | pdftocairo |

- 명조/고딕은 글꼴 이름으로 가립니다. 본문에 가장 많이 쓴 계열은 결과 전체를 감싸는 `div`에 적고, 다른 계열의 글자만 `span`으로 표시합니다. 윤명조의 `Mj`, 윤고딕의 `GO`처럼 국내 글꼴에 쓰는 약자도 알아봅니다. 이름으로 알 수 없는 글꼴(서예체·장식체, 이름이 지워진 글꼴 등)은 표시하지 않습니다.
- 본문에 가장 많이 쓴 색은 기본색으로 보고 표시하지 않습니다. 검정에 가까운 색끼리는 같은 색으로 봅니다.
- 흰색 글자의 색, 위첨자의 서식, 표 칸의 배경색은 옮기지 않습니다. 표 영역 안의 밑줄도 옮기지 않습니다.
- 밑줄, 배경색, 기울임은 도형과 글자 위치를 맞춰 추정하므로 틀릴 수 있습니다.

### 속도

쪽이 많은 문서는 쪽마다 `pdftocairo`로 SVG를 만드는 데 시간이 가장 많이 듭니다. `workers`를 올리면 그 프로세스들을 동시에 실행해 줄어듭니다. 결과는 같습니다. 대신 변환 하나가 CPU를 그만큼 씁니다. 동시에 여러 문서를 변환한다면 `workers × 동시 변환 수`가 CPU 코어 수를 넘지 않게 정하세요.

`logger`를 넘기면 변환마다 전체 시간, 쪽수, 파일 크기와 단계별 시간(밀리초)을 `debug`로 한 줄 남깁니다. 어느 단계가 느린지 볼 때 쓰세요.

Poppler 실행에는 시간 제한이 없습니다. 사용자가 올린 PDF처럼 내용을 알 수 없는 파일을 변환한다면 제한 시간을 둔 큐 작업 등에서 실행하세요.

그림은 data URI로 HTML 안에 들어가므로 결과가 커질 수 있습니다. 결과를 DB 칼럼처럼 크기 한도가 있는 곳에 저장한다면 용량 상한을 주세요. 기본값은 제한 없음입니다.

실패하면 아래 예외를 던집니다.

- `Exceptions\ExecutableNotFoundException`: pdftohtml이 없음
- `Exceptions\ConversionFailedException`: 파일 저장·실행·해석 실패(명령과 출력 포함). 디스크가 가득 찬 경우도 여기에 해당합니다
- `Exceptions\UnreadablePdfTextException`: 글꼴에 글자 정보(ToUnicode 코드표)가 없어 읽으면 알아볼 수 없는 문자열이 되는 PDF. 화면에는 정상으로 보이므로 변환하지 않고 거절합니다.

### 결과 HTML

본문 조각(`<body>` 안쪽)만 돌려줍니다. 글자 색, 배경색, 명조/고딕, 오른쪽 정렬은 `style` 속성으로 들어갑니다. 아래 두 클래스의 스타일은 제공하지 않으므로 필요하면 직접 지정하세요.

| 클래스 | 붙는 곳 |
|---|---|
| `c-framed-box` | 선으로 그린 박스(`<div>`) |
| `c-caption` | 그림이나 표 바로 아래의 짧은 출처·주석 줄(`<p>`). 예: `자료: …`, `※ …` |

그림과 표의 제목은 클래스 없이 `<figcaption>`과 `<caption>`에 들어갑니다.

각주 자리에 번호 없이 `출처:`, `번역:`, `원문:`으로 적힌 글은 각주와 섞지 않고 각주 목록 위의 "출처" 항목에 모읍니다. 항목 제목과 겹치는 `출처:` 표시는 뺍니다.

```html
<hr>
<p><strong>출처</strong></p>
<p>가상 학술지 3호.</p>
<p>번역: 가상 번역자.</p>
<hr>
<p><strong>각주</strong></p>
```

각주 링크의 `id`는 문서마다 `pdf-fn-1`, `pdf-fnref-1`부터 시작합니다. 한 화면에 변환 결과를 여러 개 넣으면 `id`가 겹쳐 링크가 다른 문서의 각주로 갈 수 있으니, 필요하면 문서마다 다르게 바꿔 주세요.

## 한계

- **글자가 이미지로만 저장된 PDF(스캔본, 글자를 그림으로 넣은 문서)는 변환하지 못합니다.** 이 라이브러리는 PDF에 들어 있는 글자 정보를 읽으므로, 글자가 없으면 빈 결과가 나옵니다. 글자 인식(OCR)은 지원하지 않습니다. 일부 쪽만 이미지인 문서에서는 그 쪽의 글이 빠집니다(그림으로 들어가는 경우도 있습니다).
- 선이 없는 표는 표로 만들지 않습니다.
- 그림 속 글자는 `alt`에만 들어갑니다.
- 캡션·목록 기호·띄어쓰기 규칙은 한국어 문서를 기준으로 만들었습니다.

## 개발

```bash
composer install
composer test
```

## 라이선스

MIT
