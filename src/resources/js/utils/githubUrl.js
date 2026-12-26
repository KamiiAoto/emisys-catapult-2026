// 取り込んだコードの同じ行を、GitHub で開く URL。GitHub 以外・コミットが分からない（zip など）ときは空文字を返す。
// 例：githubLineUrl({ source_type: 'git', source: 'https://github.com/a/b', commit_sha: '9f2c…' }, 'app/Foo.php', 13)
//   → 'https://github.com/a/b/blob/9f2c…/app/Foo.php#L13'
export function githubLineUrl(source, filePath, line) {
    const repo = /^https?:\/\/(?:www\.)?github\.com\/([\w.-]+)\/([\w.-]+?)(?:\.git)?(?:[/?#].*)?$/.exec(source?.source ?? '');
    if (source?.source_type !== 'git' || !source.commit_sha || !repo || !filePath) {
        return '';
    }
    const path = filePath.split('/').map(encodeURIComponent).join('/');
    return `https://github.com/${repo[1]}/${repo[2]}/blob/${source.commit_sha}/${path}${line ? `#L${line}` : ''}`;
}
