<?php
// includes/banners.php
// بنرهای اسلایدر صفحه اصلی (زیر استوری‌ها)

function banners_ensure_tables(): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!db_has_table('banners')) {
        DB::query("CREATE TABLE IF NOT EXISTS `banners` (
          `id` int UNSIGNED NOT NULL AUTO_INCREMENT,
          `title` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
          `subtitle` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
          `badge` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
          `image` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
          `link_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
          `sort_order` int NOT NULL DEFAULT 0,
          `is_active` tinyint(1) NOT NULL DEFAULT 1,
          `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_banners_active` (`is_active`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
}

/** بنرهای فعال برای نمایش در سایت */
function banners_active(): array {
    banners_ensure_tables();
    return DB::fetchAll('SELECT * FROM banners WHERE is_active = 1 ORDER BY sort_order ASC, id DESC');
}

/** همه بنرها برای پنل مدیریت */
function banners_all(): array {
    banners_ensure_tables();
    return DB::fetchAll('SELECT * FROM banners ORDER BY sort_order ASC, id DESC');
}

function banners_get(int $id): ?array {
    if ($id <= 0) {
        return null;
    }
    banners_ensure_tables();
    return DB::fetch('SELECT * FROM banners WHERE id = ?', [$id]);
}

/** فقط لینک‌های http(s) یا مسیر داخلی مجاز هستند */
function banners_safe_link(string $url): string {
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    return preg_match('#^(https?://|/)#i', $url) ? $url : '';
}

function banners_delete(int $id): bool {
    banners_ensure_tables();
    $row = banners_get($id);
    if (!$row) {
        return false;
    }
    DB::query('DELETE FROM banners WHERE id = ?', [$id]);
    if (!empty($row['image'])) {
        $file = UPLOAD_DIR . '/' . $row['image'];
        if (is_file($file)) {
            @unlink($file);
        }
    }
    return true;
}

function banners_save(int $id, array $data): int {
    banners_ensure_tables();
    if ($id > 0) {
        DB::update('banners', $data, 'id = ?', [$id]);
        return $id;
    }
    return DB::insert('banners', $data);
}

function banners_render_slider(): void {
    $banners = banners_active();
    if (empty($banners)) {
        return;
    }
    ?>
    <section class="home-slider-section container mb-6">
        <div class="banner-slider" id="bannerSlider">
            <div class="banner-slider__wrapper">
                <?php foreach ($banners as $index => $b): ?>
                <div class="banner-slide <?= $index === 0 ? 'active' : '' ?>" data-index="<?= $index ?>">
                    <?php
                    $href = trim((string) $b['link_url']);
                    $caption = trim((string) ($b['title'] ?? '')) ?: trim((string) ($b['subtitle'] ?? ''));
                    $alt = $caption !== '' ? $caption : 'بنر ' . ($index + 1);
                    ?>
                    <?php if ($href !== ''): ?>
                    <a href="<?= h($href) ?>" class="banner-card">
                    <?php else: ?>
                    <div class="banner-card">
                    <?php endif; ?>
                        <div class="banner-card__image">
                            <img src="<?= UPLOAD_URL . h($b['image']) ?>" alt="<?= h($alt) ?>" loading="lazy" decoding="async">
                        </div>
                    <?php if ($href !== ''): ?></a><?php else: ?></div><?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php if (count($banners) > 1): ?>
            <div class="banner-slider__dots">
                <?php foreach ($banners as $index => $b): ?>
                <button class="banner-dot <?= $index === 0 ? 'active' : '' ?>" data-index="<?= $index ?>" type="button" aria-label="بنر <?= $index + 1 ?>"></button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const slider = document.getElementById('bannerSlider');
        if (!slider) return;
        
        const wrapper = slider.querySelector('.banner-slider__wrapper');
        const slides = slider.querySelectorAll('.banner-slide');
        const dots = slider.querySelectorAll('.banner-dot');
        let current = 0;
        function showSlide(index) {
            slides.forEach((slide, i) => {
                slide.inert = i !== index;
                slide.classList.toggle('active', i === index);
            });
            dots.forEach((dot, i) => {
                dot.classList.toggle('active', i === index);
                dot.setAttribute('aria-current', String(i === index));
            });
            wrapper.style.transform = `translateX(${index * 100}%)`;
            current = index;
        }

        dots.forEach((dot, i) => dot.addEventListener('click', () => showSlide(i)));
        showSlide(0);

        // Touch sliding support
        let touchStartX = 0;
        let touchEndX = 0;

        slider.addEventListener('touchstart', (e) => {
            touchStartX = e.changedTouches[0].screenX;
        }, { passive: true });

        slider.addEventListener('touchend', (e) => {
            touchEndX = e.changedTouches[0].screenX;
            handleSwipe();
        }, { passive: true });

        function handleSwipe() {
            const swipeThreshold = 50;
            const diff = touchStartX - touchEndX;

            if (Math.abs(diff) > swipeThreshold) {
                if (diff > 0) {
                    // Swipe left -> next slide
                    showSlide((current + 1) % slides.length);
                } else {
                    // Swipe right -> prev slide
                    showSlide((current - 1 + slides.length) % slides.length);
                }
            }
        }

    });
    </script>
    <?php
}
