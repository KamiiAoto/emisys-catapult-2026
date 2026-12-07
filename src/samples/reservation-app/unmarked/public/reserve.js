// 予約フォームの送信

const form = document.querySelector('#reserve-form');

form.addEventListener('submit', (event) => {
  const needsConfirm = false;

  if (needsConfirm && !window.confirm('この内容で予約しますか？')) {
    event.preventDefault();
  }
});
