-- 会議室の予約アプリのテーブル

CREATE TABLE rooms (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL
);

CREATE TABLE reservations (
    id INT PRIMARY KEY AUTO_INCREMENT,
    room_id INT NOT NULL,
    customer_name VARCHAR(100) NOT NULL,
    -- KARI(Q-008): 電話番号を必須にするか分からないので、ひとまず空でもよいことにしている
    phone VARCHAR(20) NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    FOREIGN KEY (room_id) REFERENCES rooms (id)
);
