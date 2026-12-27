# XpressEngine 1.x

XpressEngine(XE)은 웹사이트를 만들고 콘텐츠를 관리하는 오픈소스 CMS입니다. 모듈·애드온·위젯으로 기능을 확장하고 레이아웃과 스킨으로 화면을 꾸밀 수 있습니다. 이 저장소는 **XE 1.x 코어**를 관리합니다.

[공식 릴리스](https://github.com/xpressengine/xe-core/releases) · [XE 1.x 공식 사이트](https://xe1.xpressengine.com/) · [문제 제보](https://github.com/xpressengine/xe-core/issues) · [기여 가이드](./CONTRIBUTING.md)

## 설치와 업데이트

[공식 릴리스](https://github.com/xpressengine/xe-core/releases)에서 설치할 버전의 변경 사항과 주의 사항을 먼저 읽고 배포 파일을 선택하세요. 릴리스의 **Assets**에서 `xe.`로 시작하는 배포 파일을 받으세요. GitHub가 자동으로 만드는 **Source code**와 저장소의 최신 코드는 배포 파일과 다를 수 있습니다.

| 상황 | 선택할 파일 |
|---|---|
| 새로 설치하거나 코어 전체를 교체할 때 | 전체판 `xe.버전.zip` 또는 `xe.버전.tar.gz` |
| 릴리스 노트에 명시된 이전 버전에서 변경된 파일만 갱신할 때 | `.changed.zip` 또는 `.changed.tar.gz`로 끝나는 변경판 |
| 코어를 직접 수정했거나 다른 배포판을 사용 중일 때 | 설치본과 공식 코어의 차이를 먼저 확인하고 직접 수정한 내용을 보존하세요. |

**새로 설치할 때**는 전체판을 풀어 웹 서버의 설치 경로에 올리고 브라우저에서 해당 주소를 열어 설치를 진행하세요.

**기존 사이트를 업데이트할 때**는 다음 순서로 진행하세요.

1. DB와 사이트 파일을 같은 시점으로 백업하세요. 첨부와 설정이 있는 `files/` 및 별도로 설치한 확장 기능도 포함하세요.
2. 복제한 사이트에서 업데이트와 복원을 먼저 시험하세요. 여러 버전을 건너뛸 때는 중간 버전이 필요한지 릴리스 노트에서 확인하세요.
3. 기존 `files/`와 확장을 보존하면서 설치 경로에 파일을 덮어쓰세요. 관리자 화면에서 필요한 모듈 업데이트를 실행하고 화면 하단의 **캐시파일 재생성**을 누르세요.
4. PC와 모바일에서 로그인, 글쓰기, 댓글 등록, 첨부파일 업로드와 다운로드를 확인하세요.

## XE 1.11.x 실행 환경

| 항목 | 확인할 내용 |
|---|---|
| PHP | 웹 설치 프로그램의 하한은 5.3.0이며 5.6.4 미만에서는 경고를 표시합니다. 1.11.x는 PHP 8을 공식 지원하지 않습니다. |
| 데이터베이스 | 기존 MySQL 하한은 4.1입니다. MySQL과 MariaDB에서는 PHP의 MySQLi 확장을 확인하세요. 코어에는 MS SQL Server와 CUBRID 드라이버도 있습니다. |
| PHP 확장과 설정 | XML을 활성화하고 `php.ini`에서 `session.auto_start = Off`로 설정하세요. 설치 화면에서 GD(GIF 지원), Fileinfo, iconv도 확인하세요. |
| 파일 쓰기 | 설치할 때 PHP가 설치 경로 또는 그 아래의 `files/` 디렉터리에 쓸 수 있어야 합니다. |

**1.11.7의 주요 기능**은 PHP 7.2.34·7.4.3과 MariaDB의 InnoDB·MyISAM에서 확인했습니다. 설치 프로그램의 최소 조건을 충족해도 사용하는 확장 기능과 DB 조합에 따라 동작이 달라질 수 있습니다.

PHP 5.x와 7.x는 [PHP 프로젝트의 지원이 종료된 버전](https://www.php.net/eol.php)입니다. 기존 사이트를 운영할 때는 서버 제공 업체의 보안 업데이트 제공 여부를 확인하세요.

## 참여하기

버그를 발견했거나 개선할 점이 있다면 [기존 이슈](https://github.com/xpressengine/xe-core/issues)를 검색한 뒤 XE·PHP·DB 버전과 재현 방법을 알려 주세요. 공개 글에는 개인정보나 접속 정보가 담긴 설정 파일과 로그를 올리지 마세요.

코드 변경은 `develop` 브랜치를 대상으로 제안해 주세요. [기여 가이드](./CONTRIBUTING.md)에서 작성 규칙과 검토 방법을 확인할 수 있습니다.

[XE 1.x 기여자](https://xe1.xpressengine.com/contributors) · [GitHub 기여자](https://github.com/xpressengine/xe-core/graphs/contributors)

## 라이선스

Copyright 2014 XEHub. <https://www.xehub.io>

이 버전의 XE 1.x 코어는 [GNU Lesser General Public License 2.1 이상](./LICENSE)에 따라 배포됩니다.
