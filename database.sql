CREATE DATABASE IF NOT EXISTS db_smiski
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;
USE db_smiski;

CREATE TABLE users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    phone VARCHAR(20),
    address TEXT,
    profile_picture VARCHAR(255) NULL,
    street_address VARCHAR(255) NULL,
    region_code VARCHAR(10) NULL,
    region_name VARCHAR(100) NULL,
    province_code VARCHAR(10) NULL,
    province_name VARCHAR(100) NULL,
    city_code VARCHAR(10) NULL,
    city_name VARCHAR(100) NULL,
    barangay_code VARCHAR(10) NULL,
    barangay_name VARCHAR(100) NULL,
    role ENUM('admin', 'customer') DEFAULT 'customer',
    status ENUM('active', 'inactive') DEFAULT 'active',
    email_verified_at DATETIME NULL,
    terms_accepted_at DATETIME NULL,
    terms_version VARCHAR(20) NULL,
    privacy_policy_version VARCHAR(20) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_email (email),
    INDEX idx_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_consents (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    terms_version VARCHAR(20) NOT NULL,
    privacy_version VARCHAR(20) NOT NULL,
    accepted_at DATETIME NOT NULL,
    consent_method ENUM('website_registration', 'updated_policy_acknowledgment', 'legacy_import') NOT NULL,
    terms_document_hash CHAR(64) NULL,
    privacy_document_hash CHAR(64) NULL,
    UNIQUE KEY uq_user_consent_revision (user_id, terms_version, privacy_version, terms_document_hash, privacy_document_hash),
    INDEX idx_user_consents_accepted_at (user_id, accepted_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE email_verification_otps (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    otp_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    used_at DATETIME NULL,
    last_sent_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_email_verification_user (user_id),
    INDEX idx_email_verification_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_reset_otps (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    otp_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    used_at DATETIME NULL,
    last_sent_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_password_reset_user (user_id),
    INDEX idx_password_reset_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE otp_request_limits (
    workflow ENUM('signup', 'password_reset') NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    window_started_at DATETIME NOT NULL,
    request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    last_requested_at DATETIME NULL,
    PRIMARY KEY (workflow, ip_hash),
    INDEX idx_otp_request_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    status ENUM('active', 'inactive') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(200) NOT NULL,
    description TEXT,
    category_id INT,
    price DECIMAL(10,2) NOT NULL,
    stock_quantity INT DEFAULT 0,
    availability_override ENUM('pre_order', 'restocking') NULL DEFAULT NULL,
    image VARCHAR(255),
    status ENUM('active', 'inactive') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
    INDEX idx_status (status),
    INDEX idx_category (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE discounts (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(500) NULL,
    discount_type VARCHAR(20) NOT NULL,
    discount_value DECIMAL(10,2) NOT NULL,
    min_purchase DECIMAL(10,2) NOT NULL DEFAULT 0,
    min_completed_orders INT NOT NULL DEFAULT 0,
    usage_limit INT NULL,
    start_date DATE NULL,
    end_date DATE NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_discount_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
    id INT PRIMARY KEY AUTO_INCREMENT,
    order_number VARCHAR(50) UNIQUE NOT NULL,
    customer_id INT NOT NULL,
    customer_name VARCHAR(100) NOT NULL,
    phone VARCHAR(20),
    delivery_address TEXT,
    delivery_street VARCHAR(255) NULL,
    delivery_region_code VARCHAR(10) NULL,
    delivery_region_name VARCHAR(100) NULL,
    delivery_province_code VARCHAR(10) NULL,
    delivery_province_name VARCHAR(100) NULL,
    delivery_city_code VARCHAR(10) NULL,
    delivery_city_name VARCHAR(100) NULL,
    delivery_barangay_code VARCHAR(10) NULL,
    delivery_barangay_name VARCHAR(100) NULL,
    payment_method VARCHAR(50) DEFAULT 'cod',
    payment_receipt VARCHAR(255) NULL,
    payment_status VARCHAR(50) DEFAULT 'unpaid',
    customer_received_at TIMESTAMP NULL DEFAULT NULL,
    subtotal DECIMAL(10,2) NOT NULL DEFAULT 0,
    discount_type VARCHAR(100) DEFAULT NULL,
    discount_id INT NULL,
    discount_amount DECIMAL(10,2) DEFAULT 0,
    shipping_cost DECIMAL(10,2) DEFAULT 0,
    tax_amount DECIMAL(10,2) DEFAULT 0,
    total_amount DECIMAL(10,2) NOT NULL,
    status ENUM('pending', 'processing', 'shipped', 'delivered', 'cancelled') DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_orders_discount FOREIGN KEY (discount_id) REFERENCES discounts(id) ON DELETE SET NULL,
    INDEX idx_status (status),
    INDEX idx_customer (customer_id),
    INDEX idx_order_number (order_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
    id INT PRIMARY KEY AUTO_INCREMENT,
    order_id INT NOT NULL,
    product_id INT NOT NULL,
    product_name VARCHAR(200) NOT NULL,
    quantity INT NOT NULL,
    stock_deducted_quantity INT NULL DEFAULT NULL,
    price DECIMAL(10,2) NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
    INDEX idx_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE activity_logs (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NULL,
    action VARCHAR(100) NOT NULL,
    description TEXT,
    ip_address VARCHAR(45),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_action (action),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE contact_messages (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NULL,
    sender_type ENUM('guest', 'registered_customer') NOT NULL DEFAULT 'guest',
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL,
    subject VARCHAR(200) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) DEFAULT 0,
    admin_reply TEXT NULL,
    replied_at DATETIME NULL,
    reply_seen_at DATETIME NULL,
    reply_emailed_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_is_read (is_read),
    INDEX idx_contact_user (user_id),
    INDEX idx_contact_sender_type (sender_type),
    CONSTRAINT fk_contact_messages_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cart_items (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    product_id INT NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_cart_user_product (user_id, product_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE saved_products (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    product_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_saved_user_product (user_id, product_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_reviews (
    id INT PRIMARY KEY AUTO_INCREMENT,
    product_id INT NOT NULL,
    customer_id INT NOT NULL,
    order_id INT NULL,
    rating TINYINT NOT NULL,
    review_title VARCHAR(120) NULL,
    review_text TEXT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    moderated_by INT NULL,
    moderated_at DATETIME NULL,
    deleted_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_review_order_customer_product (order_id, customer_id, product_id),
    KEY idx_review_product_status_rating_created (product_id, status, deleted_at, rating, created_at, id),
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (moderated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_review_images (
    id INT PRIMARY KEY AUTO_INCREMENT,
    review_id INT NOT NULL,
    image_path VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_review_images_review_id (review_id),
    FOREIGN KEY (review_id) REFERENCES product_reviews(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_settings (
    id INT PRIMARY KEY AUTO_INCREMENT,
    setting_key VARCHAR(100) UNIQUE NOT NULL,
    setting_value TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE smis_conversations (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NULL,
    guest_key CHAR(64) NULL,
    started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_message_at DATETIME NULL,
    message_count INT NOT NULL DEFAULT 0,
    handed_off_message_id INT NULL,
    INDEX idx_smis_conv_user (user_id),
    INDEX idx_smis_conv_last (last_message_at),
    CONSTRAINT fk_smis_conv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_smis_conv_handoff FOREIGN KEY (handed_off_message_id) REFERENCES contact_messages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE smis_messages (
    id INT PRIMARY KEY AUTO_INCREMENT,
    conversation_id INT NOT NULL,
    role ENUM('user', 'assistant') NOT NULL,
    content TEXT NOT NULL,
    tools_used VARCHAR(255) NULL,
    is_error TINYINT(1) NOT NULL DEFAULT 0,
    prompt_tokens INT NULL,
    output_tokens INT NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_smis_msg_conv (conversation_id, id),
    INDEX idx_smis_msg_created (created_at),
    INDEX idx_smis_msg_ip (ip_address, created_at),
    CONSTRAINT fk_smis_msg_conv FOREIGN KEY (conversation_id) REFERENCES smis_conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_seen_markers (
    admin_id INT NOT NULL,
    section VARCHAR(20) NOT NULL,
    last_seen_id INT NOT NULL DEFAULT 0,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (admin_id, section),
    FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO users (full_name, email, password, phone, role, status) VALUES
('Administrator', 'admin@admin.com', '$2y$10$Vz0OArAk1JWPJF72kiRIVOe/SNZjB1qzNUxv7/BgNsqyBnyk4Va2C', '09123456789', 'admin', 'active'),
('System Admin', 'admin@ecommerce.com', '$2y$10$RHg32NHwtpkBiAjoOPc3buu3jpsp1Tmh/C6h2AnfkiZ23MjA9f.Ue', '09123456788', 'admin', 'active');

INSERT INTO users (
    full_name, email, password, phone, address, street_address,
    region_code, region_name, province_code, province_name,
    city_code, city_name, barangay_code, barangay_name, role, status,
    email_verified_at, terms_accepted_at, terms_version, privacy_policy_version
) VALUES (
    'Demo Customer', 'demo.customer@example.com', '$2y$10$ZkxfIPnkJDgNlk/BUy.3UeC5Q.CjErK0XQkrKXU7.QlHMDQd3KDgy', '09120000000',
    '123 Sample Street, Demo Barangay, Demo City, Demo Province, Philippines',
    '123 Sample Street',
    'DEMO-REG', 'Demo Region', 'DEMO-PROV', 'Demo Province',
    'DEMO-CITY', 'Demo City', 'DEMO-BRGY', 'Demo Barangay',
    'customer', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP(), '1.4', '1.4'
);

SET @demo_customer_id = LAST_INSERT_ID();

INSERT INTO user_consents (
    user_id, terms_version, privacy_version, accepted_at, consent_method,
    terms_document_hash, privacy_document_hash
) VALUES (
    @demo_customer_id, '1.4', '1.4', UTC_TIMESTAMP(), 'website_registration',
    '6172efcab827580f45d693e854b245c2582589cd51d477171bbdaecdcfd3264d', 'dd2099494dd18ca62c427b1054c09d4edd04507ade4e78ec7db27f403546731c'
);

INSERT INTO categories (id, name, status) VALUES
(1, 'Construction Series', 'active'),
(2, 'Birthday Series', 'active'),
(3, 'Smiski Sunday', 'active'),
(4, 'Smiski Hippers', 'active'),
(5, 'Moving Series', 'active'),
(6, 'Exercising Series', 'active'),
(7, 'Dressing Series', 'active'),
(8, '@Work Series', 'active'),
(9, 'Museum Series', 'active'),
(10, 'Bed Series', 'active'),
(11, 'Living Series', 'active'),
(12, 'Bath Series', 'active'),
(13, 'Toilet Series', 'active'),
(14, 'Series 4', 'active'),
(15, 'Series 3', 'active'),
(16, 'Series 2', 'active'),
(17, 'Series 1', 'active'),
(18, 'Bundle Series', 'active');

INSERT INTO products (name, description, category_id, price, stock_quantity, status) VALUES

('SMISKI Digging a Hole', 'SMISKI digs holes anywhere. Is it really okay to dig a hole there?', 1, 499.00, 20, 'active'),
('SMISKI Crushing Rock', 'SMISKI can break through hard ground. They are powerful. Can they make it to the other corner?', 1, 499.00, 20, 'active'),
('SMISKI Tightening Bolt', 'SMISKI tightens bolts. A diligent and anxious worker, they must make everything strong.', 1, 499.00, 20, 'active'),
('SMISKI Measuring', 'SMISKI is looking for a corner that is just the right size. This corner might be a little too narrow.', 1, 499.00, 20, 'active'),
('SMISKI Directing Traffic', 'SMISKI watches over the safety of the construction site. Please proceed with caution.', 1, 499.00, 20, 'active'),
('SMISKI Secretly Removes Bolt', 'They love mischief. Do your job properly.', 1, 499.00, 20, 'active'),

('SMISKI Giving a Bouquet', 'SMISKI is giving a flower bouquet. They are a bit of a cheesy romantic.', 2, 499.00, 20, 'active'),
('SMISKI Wrapped Up', 'SMISKI pretends to be a present. Does anyone want a gift?', 2, 499.00, 20, 'active'),
('SMISKI Popping Confetti', 'SMISKI is popping a confetti cannon. SMISKI is playful and loves to party.', 2, 499.00, 20, 'active'),
('SMISKI Birthday Message', 'SMISKI carries a birthday message conversation heart. They are shy and need a little help communicating!', 2, 499.00, 20, 'active'),
('Little SMISKI Decorating', 'Little SMISKI work together to decorate a birthday party. Where should they hang the banner?', 2, 499.00, 20, 'active'),
('SMISKI Tasting', 'SMISKI is tasting a birthday cake. Oh no... they are getting full and cannot eat any more.', 2, 499.00, 20, 'active'),

('SMISKI Blowing Bubbles', 'SMISKI is playing with soap and wants to fill the corner with bubbles!', 3, 499.00, 20, 'active'),
('SMISKI Paper Airplane', 'SMISKI flies paper airplanes and dreams of travelling far away someday.', 3, 499.00, 20, 'active'),
('SMISKI Sunbathing', 'SMISKI is taking a warm nap in the sun with Cat SMISKI sleeping on their tummy.', 3, 499.00, 20, 'active'),
('SMISKI Sing-Along', 'SMISKI sings while playing the guitar! SMISKI is spellbound by SMISKI is own song in the corner.', 3, 499.00, 20, 'active'),
('SMISKI Skateboarding', 'SMISKI is so cool riding a skateboard! Where should SMISKI go play today?', 3, 499.00, 20, 'active'),
('SMISKI Gardening', 'SMISKI loves flowers!! Did a sprout grow from SMISKI is head because they watered the plants too much?', 3, 499.00, 20, 'active'),

('SMISKI on His Smartphone', 'SMISKI cannot let go of his phone at any time.', 4, 599.00, 20, 'active'),
('SMISKI Trying to Climb', 'SMISKI wants to climb the wall but cannot.', 4, 599.00, 20, 'active'),
('SMISKI Looking Out', 'SMISKI looks into the distance. What do you see...?', 4, 599.00, 20, 'active'),
('SMISKI Sticking', 'SMISKI is stuck to the wall and trying hard not to slip down.', 4, 599.00, 20, 'active'),
('SMISKI Dozing', 'SMISKI dozes off on anything.', 4, 599.00, 20, 'active'),
('SMISKI Upside Down', 'SMISKI loves thrills. Be careful not to fall off.', 4, 599.00, 20, 'active'),

('SMISKI Carrying Ladder', 'SMISKI is carrying a ladder. It is time to get to work.', 5, 499.00, 20, 'active'),
('SMISKI Balancing Boxes', 'SMISKI is carefully balancing packages. It is difficult to see what is in front of him.', 5, 499.00, 20, 'active'),
('SMISKI Decorating', 'SMISKI is holding his favorite lamp. How will he decorate his room?', 5, 499.00, 20, 'active'),
('Little SMISKI Teamwork', 'Little SMISKI need to move a large box. Can they work together to get the job done?', 5, 499.00, 20, 'active'),
('Green Thumb SMISKI', 'SMISKI is carrying a cactus. This plant will add life to his new corner!', 5, 499.00, 20, 'active'),
('SMISKI Falling Down', 'SMISKI trips and falls with his package. Is the package damaged?', 5, 499.00, 20, 'active'),

('SMISKI Doing Crunches', 'SMISKI is working his abs. Do you think his muffin top is cute?', 6, 499.00, 20, 'active'),
('SMISKI Aerobics', 'SMISKI is doing aerobics. Let is work out! One two, One two...', 6, 499.00, 20, 'active'),
('Little SMISKI Balance', 'Little SMISKI is on a balance ball. Do you want to train your core?', 6, 499.00, 20, 'active'),
('SMISKI Dumbbell', 'SMISKI is doing weight training. It is too heavy to lift!', 6, 499.00, 20, 'active'),
('SMISKI Hoop', 'SMISKI hooping. SMISKI is having fun and breaking a sweat.', 6, 499.00, 20, 'active'),
('SMISKI Stretch', 'SMISKI is doing stretches. Stretching is very important before exercise!', 6, 499.00, 20, 'active'),

('SMISKI Underpants', 'SMISKI putting on underpants. He is embarrassed, so he is sneaking around so he cannot be seen.', 7, 499.00, 20, 'active'),
('SMISKI Struggling', 'A sad SMISKI who is trying on a sweater but cannot get his head through.', 7, 499.00, 20, 'active'),
('SMISKI Loose Pants', 'SMISKI is at a loss because his pants are too big.', 7, 499.00, 20, 'active'),
('SMISKI Putting On Socks', 'SMISKI is putting on socks. He cannot wear them well because he is wobbling standing on one leg.', 7, 499.00, 20, 'active'),
('SMISKI Sweater', 'SMISKI is trying on a sweater. Will it fit?', 7, 499.00, 20, 'active'),
('SMISKI Tight Pants', 'SMISKI is trying on tight pants. He is desperately trying to get them on!', 7, 499.00, 20, 'active'),

('SMISKI Approving', 'SMISKI praises your work from the corner. He is good at complimenting everything.', 8, 499.00, 20, 'active'),
('SMISKI Researching', 'SMISKI is searching for something on his computer. He has trouble hitting the keys.', 8, 499.00, 20, 'active'),
('SMISKI Presenting', 'SMISKI is presenting. He likes to explain to the group but he is always nervous.', 8, 499.00, 20, 'active'),
('SMISKI Good Idea', 'SMISKI is inspired. The light bulb means he has a good idea.', 8, 499.00, 20, 'active'),
('SMISKI On the Road', 'SMISKI hurries to work. He pretends to be an executive although he is often late.', 8, 499.00, 20, 'active'),
('Little SMISKI Group Think', 'SMISKI are deliberating in the meeting. They think that three heads are better than one!', 8, 499.00, 20, 'active'),

('Smiski The Source', 'Inspired by classic art depicting the origin of life, lying down in an analytical pose.', 9, 499.00, 20, 'active'),
('Smiski Fuzin&Raijin', 'Bringing the legendary Japanese wind and thunder gods to life in a cute, glowing Smiski style.', 9, 499.00, 20, 'active'),
('Smiski Bacchus', 'Inspired by the god of wine and merrymaking, sitting relaxed with grape-like details.', 9, 499.00, 20, 'active'),
('Smiski Vela’zquez', 'Taking cues from Diego Velázquez is classic portrait style, holding a tiny art frame or palette.', 9, 499.00, 20, 'active'),
('Smiski Dali', 'Styled after the surrealist artist Salvador Dalí, featuring distinct imagery echoing his famous art.', 9, 499.00, 20, 'active'),
('Smiski Pearl Earring', 'Inspired by Johannes Vermeer is Girl with a Pearl Earring, wearing a pearl-like accessory while glancing sideways.', 9, 499.00, 20, 'active'),

('SMISKI before rest', 'Stretching out and getting ready to rest after a long day.', 10, 499.00, 20, 'active'),
('SMISKI Sleepy', 'Getting drowsy and struggling to keep heavy eyes open near the bed.', 10, 499.00, 20, 'active'),
('SMISKI co-sleeping', 'Cuddled up closely and sleeping side by side with a buddy for a sound sleep.', 10, 499.00, 20, 'active'),
('SMISKI reading', 'Flipping through a favorite book right before sleep overtakes them.', 10, 499.00, 20, 'active'),
('SMISKI at sleep', 'Fast asleep and peacefully resting without a single care in the world.', 10, 499.00, 20, 'active'),
('SMISKI fussing', 'Restless and tossing in bed because they are having trouble falling asleep.', 10, 499.00, 20, 'active'),

('Smiski Daydreaming', 'Lost in thought with their mind wandering in the middle of the living room.', 11, 499.00, 20, 'active'),
('Smiski Playing', 'Joyfully occupied and playing with a tiny object inside the room.', 11, 499.00, 20, 'active'),
('Smiski Hiding', 'Expertly tucked away in a corner or under furniture so they will not be spotted.', 11, 499.00, 20, 'active'),
('Smiski Nap Time', 'Chilling and squeezing in a quick afternoon snooze in the living room.', 11, 499.00, 20, 'active'),
('Smiski Thinking', 'Resting their chin on their hand, deeply in thought while observing their corner.', 11, 499.00, 20, 'active'),
('Smiski Lifting', 'Pretending to lift something heavy even though they are just wrestling with a tiny object.', 11, 499.00, 20, 'active'),

('Smiski Shampooing', 'Smiski trying to copy how to shampoo while sitting in the corner.', 12, 499.00, 20, 'active'),
('Smiski Not Looking', 'Very shy Smiski that does not know where to look but sometimes sneaks through the hands.', 12, 499.00, 20, 'active'),
('Smiski Scrubbing', 'Smiski that loves to scrub each other. It seems that it will continue until Smiski Little is satisfied.', 12, 499.00, 20, 'active'),
('Smiski With Duck', 'A Smiski that wants to play with Duck in the bathtub but is scared to do so. Looks a little bit sad.', 12, 499.00, 20, 'active'),
('Smiski Dazed', 'A Smiski relaxing and enjoying the bath. Maybe it stayed too much inside the hot tub and became slim.', 12, 499.00, 20, 'active'),
('Smiski Looking', 'A Smiski that saw bathroom for the first time and is very surprised. Thinks it is the biggest discovery of this century.', 12, 499.00, 20, 'active'),

('Smiski Peek-A-Boo', 'Smiski that likes to peek from the inside of the Toilet Paper roll.', 13, 499.00, 20, 'active'),
('Smiski Little (Smelly)', 'These Smiski Little are always holding breath because they are very sensitive to smell.', 13, 499.00, 20, 'active'),
('Smiski Squatting', 'This Smiski is always squatting but does not know why. It turns around too much that the eyes meet occasionally.', 13, 499.00, 20, 'active'),
('Smiski Helping Out', 'A Smiski that wants to help in case the paper runs out. But does not realize that the toilet paper is too tiny.', 13, 499.00, 20, 'active'),
('Smiski Resting', 'This Smiski is always thinking something. Maybe observing the restroom or copying the people who sit on the toilet.', 13, 499.00, 20, 'active'),
('Smiski Holding In', 'A Smiski that is holding in too long to even move and does not know what to do.', 13, 499.00, 20, 'active'),

('Smiski Sneaking', 'Always sneaking and secretly moving. The destination is unknown. Does not like to be found.', 14, 499.00, 20, 'active'),
('Smiski Scared', 'Smiski that wants to go down but is scared to. Always looking down to see what is there.', 14, 499.00, 20, 'active'),
('Smiski Relaxing', 'A Smiski that is full and cannot move. Loves to stretch legs while leaning against the wall.', 14, 499.00, 20, 'active'),
('Smiski Lazy', 'A Smiski that is always lazy. Too lazy to even notice Little Lazy Smiski on the top.', 14, 499.00, 20, 'active'),
('Smiski Stuck', 'A Smiski who got stuck on a way to somewhere. It seems that it cannot grasp its body size.', 14, 499.00, 20, 'active'),
('Smiski Defeated', 'A Smiski that is defeated because it cannot find any favorite corner. Sometimes used as a stepping stone for other Smiski.', 14, 499.00, 20, 'active'),

('Smiski Bridge', 'Always deep in thought. To think flexibly, one must act flexibly!... which is the reason for this pose.', 15, 499.00, 20, 'active'),
('Smiski Peeking', 'Finds comfort in high places and likes to look down at the scenery below. Checks things out from a safe distance.', 15, 499.00, 20, 'active'),
('Smiski Climbing', 'Curious of what is waiting at the top of the hanging string, this Smiski will climb up without hesitation.', 15, 499.00, 20, 'active'),
('Smiski Little (Series 3)', 'Little Smiski have made their appearance! For some reason these little ones like to line up against the wall in this pose.', 15, 499.00, 20, 'active'),
('Smiski Hiding', 'Likes to be in small, cosy places. Often found underneath towels and blankets, looking around its surroundings.', 15, 499.00, 20, 'active'),
('Smiski Handstand', 'Always found doing a handstand against the wall. The peeking Smiski from Series 2 is always trying to copy this.', 15, 499.00, 20, 'active'),

('Smiski Kneeling', 'Often sits with knees folded. Has a kind heart but is a little awkward showing it in front of other people.', 16, 499.00, 20, 'active'),
('Smiski Climbing (Series 2)', 'This Smiski is action is too slow. Often spotted trying to climb over things but never quite making it.', 16, 499.00, 20, 'active'),
('Smiski Daydreaming (Series 2)', 'Likes to daydream all day long. Most of the time, this Smiski is lost in its own world.', 16, 499.00, 20, 'active'),
('Smiski Pushing', 'Always pushing things together to create the perfect hiding spot.', 16, 499.00, 20, 'active'),
('Smiski Peeking (Series 2)', 'A playful Smiski who likes to look out at the world from an upside-down point of view.', 16, 499.00, 20, 'active'),
('Smiski Listening', 'Curious about the sounds coming in from next door, this Smiski is always listening in.', 16, 499.00, 20, 'active'),

('Smiski Hugging Knees', 'Always in the corner hugging onto the knees, staring out into the distance pensive in thought.', 17, 499.00, 20, 'active'),
('Smiski Sitting', 'Often found sitting silently and gazing down at something. Has a wary personality and prefers being alone.', 17, 499.00, 20, 'active'),
('Smiski Looking Back', 'A Smiski that scares easily. When found, it will turn back and stare at you in surprise.', 17, 499.00, 20, 'active'),
('Smiski Lounging', 'A lazy Smiski that likes to lie down and lounge about. Does not like anything that involves moving or exercise.', 17, 499.00, 20, 'active'),
('Smiski Hiding (Series 1)', 'Hiding is his specialty. Finds all sorts of spots to hide in. Feels most at home in small, narrow places.', 17, 499.00, 20, 'active'),
('Smiski Peeking (Series 1)', 'Always hunched over and peeking in from the corner. Needs to gather up courage before approaching anything.', 17, 499.00, 20, 'active'),


('Construction Bundle Series', 'Complete set of 6 Construction Series Smiski figures featuring digging, crushing, and site work.', 18, 2994.00, 5, 'active'),
('Birthday Bundle Series', 'Complete set of 6 Birthday Series Smiski figures featuring bouquets, presents, and party celebrations.', 18, 2994.00, 5, 'active'),
('Smiski Sunday Bundle Series', 'Complete set of 6 Smiski Sunday figures featuring bubbles, paper airplanes, and sunbathing.', 18, 2994.00, 5, 'active'),
('Smiski Hippers Bundle Series', 'Complete set of 6 Smiski Hippers figures designed to attach to phones, walls, and small ledges.', 18, 3594.00, 5, 'active'),
('Moving Bundle Series', 'Complete set of 6 Moving Series Smiski figures featuring boxes, ladders, and room decor.', 18, 2994.00, 5, 'active'),
('Exercising Bundle Series', 'Complete set of 6 Exercising Series Smiski figures featuring crunches, weights, and aerobics.', 18, 2994.00, 5, 'active'),
('Dressing Bundle Series', 'Complete set of 6 Dressing Series Smiski figures struggling with sweaters, pants, and socks.', 18, 2994.00, 5, 'active'),
('@Work Bundle Series', 'Complete set of 6 @Work Series Smiski figures featuring computers, presentations, and office tasks.', 18, 2994.00, 5, 'active'),
('Museum Bundle Series', 'Complete set of 6 Museum Series Smiski figures inspired by classical art and masterpieces.', 18, 2994.00, 5, 'active'),
('Bed Bundle Series', 'Complete set of 6 Bed Series Smiski figures featuring sleeping, reading, and bedtime rest.', 18, 2994.00, 5, 'active'),
('Living Bundle Series', 'Complete set of 6 Living Series Smiski figures featuring daydreaming, playing, and relaxing at home.', 18, 2994.00, 5, 'active'),
('Bath Bundle Series', 'Complete set of 6 Bath Series Smiski figures featuring shampooing, scrubbing, and bathtub fun.', 18, 2994.00, 5, 'active'),
('Toilet Bundle Series', 'Complete set of 6 Toilet Series Smiski figures featuring peek-a-boo and restroom antics.', 18, 2994.00, 5, 'active'),
('Series 4 Bundle Series', 'Complete set of 6 original Smiski Series 4 figures featuring sneaking and lazy poses.', 18, 2994.00, 5, 'active'),
('Series 3 Bundle Series', 'Complete set of 6 original Smiski Series 3 figures featuring handstands and bridging.', 18, 2994.00, 5, 'active'),
('Series 2 Bundle Series', 'Complete set of 6 Smiski Series 2 figures featuring kneeling, daydreaming, and pushing poses.', 18, 2994.00, 5, 'active'),
('Series 1 Bundle Series', 'Complete set of 6 original Smiski Series 1 figures featuring hugging knees and classic hiding poses.', 18, 2994.00, 5, 'active');

UPDATE products p
JOIN categories c ON c.id = p.category_id
SET p.image = 'assets/uploads/products/SMISKI Living Bundle Series.jpg'
WHERE c.name = 'Bundle Series' AND p.name = 'Living Bundle Series';

UPDATE products p
JOIN categories c ON c.id = p.category_id
SET p.image = 'assets/uploads/products/Smiski Hiding1.png'
WHERE c.name = 'Series 3' AND p.name = 'Smiski Hiding';

INSERT INTO system_settings (setting_key, setting_value) VALUES
('shipping_cost', '120'),
('tax_rate', '12'),
('loyalty_discount_rate', '5'),
('loyalty_min_purchases', '5'),
('store_schema_version', '3'),
('smis_enabled', '1'),
('smis_retention_days', '90');

INSERT INTO orders (
    order_number, customer_id, customer_name, phone, delivery_address,
    delivery_street, delivery_region_code, delivery_region_name,
    delivery_province_code, delivery_province_name, delivery_city_code,
    delivery_city_name, delivery_barangay_code, delivery_barangay_name,
    payment_method, payment_status, subtotal, discount_type, discount_amount,
    shipping_cost, tax_amount, total_amount, status
) VALUES
('ORD-20261207-9001', @demo_customer_id, 'Demo Customer', '09120000000', '123 Sample Street, Demo Barangay, Demo City, Demo Province, Philippines', '123 Sample Street', 'DEMO-REG', 'Demo Region', 'DEMO-PROV', 'Demo Province', 'DEMO-CITY', 'Demo City', 'DEMO-BRGY', 'Demo Barangay', 'Cash on Delivery (COD)', 'unpaid', 1497.00, 'None', 0.00, 120.00, 179.64, 1796.64, 'pending'),
('ORD-20261207-9002', @demo_customer_id, 'Demo Customer', '09120000000', '123 Sample Street, Demo Barangay, Demo City, Demo Province, Philippines', '123 Sample Street', 'DEMO-REG', 'Demo Region', 'DEMO-PROV', 'Demo Province', 'DEMO-CITY', 'Demo City', 'DEMO-BRGY', 'Demo Barangay', 'Credit / Debit Card', 'paid', 998.00, 'None', 0.00, 120.00, 119.76, 1237.76, 'processing'),
('ORD-20261207-9003', @demo_customer_id, 'Demo Customer', '09120000000', '123 Sample Street, Demo Barangay, Demo City, Demo Province, Philippines', '123 Sample Street', 'DEMO-REG', 'Demo Region', 'DEMO-PROV', 'Demo Province', 'DEMO-CITY', 'Demo City', 'DEMO-BRGY', 'Demo Barangay', 'Credit / Debit Card', 'paid', 1198.00, 'None', 0.00, 120.00, 143.76, 1461.76, 'shipped'),
('ORD-20261207-9004', @demo_customer_id, 'Demo Customer', '09120000000', '123 Sample Street, Demo Barangay, Demo City, Demo Province, Philippines', '123 Sample Street', 'DEMO-REG', 'Demo Region', 'DEMO-PROV', 'Demo Province', 'DEMO-CITY', 'Demo City', 'DEMO-BRGY', 'Demo Barangay', 'Cash on Delivery (COD)', 'paid', 499.00, 'None', 0.00, 120.00, 59.88, 678.88, 'delivered'),
('ORD-20261207-9005', @demo_customer_id, 'Demo Customer', '09120000000', '123 Sample Street, Demo Barangay, Demo City, Demo Province, Philippines', '123 Sample Street', 'DEMO-REG', 'Demo Region', 'DEMO-PROV', 'Demo Province', 'DEMO-CITY', 'Demo City', 'DEMO-BRGY', 'Demo Barangay', 'Cash on Delivery (COD)', 'unpaid', 1497.00, 'None', 0.00, 120.00, 179.64, 1796.64, 'cancelled');

INSERT INTO order_items (order_id, product_id, product_name, quantity, price, subtotal) VALUES
((SELECT id FROM orders WHERE order_number = 'ORD-20261207-9001'), 1, 'SMISKI Digging a Hole', 1, 499.00, 499.00),
((SELECT id FROM orders WHERE order_number = 'ORD-20261207-9001'), 2, 'SMISKI Crushing Rock', 2, 499.00, 998.00),
((SELECT id FROM orders WHERE order_number = 'ORD-20261207-9002'), 7, 'SMISKI Giving a Bouquet', 2, 499.00, 998.00),
((SELECT id FROM orders WHERE order_number = 'ORD-20261207-9003'), 19, 'SMISKI on His Smartphone', 2, 599.00, 1198.00),
((SELECT id FROM orders WHERE order_number = 'ORD-20261207-9004'), 3, 'SMISKI Tightening Bolt', 1, 499.00, 499.00),
((SELECT id FROM orders WHERE order_number = 'ORD-20261207-9005'), 8, 'SMISKI Wrapped Up', 3, 499.00, 1497.00);

INSERT INTO discounts (name, description, discount_type, discount_value, min_purchase, min_completed_orders, usage_limit, start_date, end_date, is_active) VALUES
('Loyal Customer Discount', 'Automatic reward for customers with at least 5 completed (delivered) orders.', 'percentage', 5.00, 0, 5, NULL, NULL, NULL, 1);
