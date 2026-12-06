// 予約フォームの送信

const form = document.querySelector('#reserve-form');

form.addEventListener('submit', (event) => {
  // KARI(Q-009): 送る前に確認のダイアログを出すか分からないので、ひとまず出さずにそのまま送っている
  const needsConfirm = false;

  if (needsConfirm && !window.confirm('この内容で予約しますか？')) {
    event.preventDefault();
  }
});
