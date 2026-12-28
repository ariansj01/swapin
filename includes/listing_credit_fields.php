<?php if (!$mtListingRoom && $myListings): ?>
<fieldset class="lv-credit-fields" data-credit-digits="<?= $creditDigits ?>">
  <input type="hidden" name="credit_amount" value="">
        <div class="lv-sheet__section">
          <h3 class="lv-sheet__section-title">آیا مایل به پرداخت یا دریافت اختلاف قیمت هستید؟</h3>
          <div class="lv-radio-group">
            <div class="lv-radio-option">
              <input type="radio" name="credit_direction" id="<?= $prefix ?>-credit-pay" value="pay">
              <label for="<?= $prefix ?>-credit-pay">پرداخت می‌کنم</label>
            </div>
            <div class="lv-radio-option">
              <input type="radio" name="credit_direction" id="<?= $prefix ?>-credit-receive" value="receive">
              <label for="<?= $prefix ?>-credit-receive">دریافت می‌کنم</label>
            </div>
            <div class="lv-radio-option">
              <input type="radio" name="credit_direction" id="<?= $prefix ?>-credit-none" value="none" checked>
              <label for="<?= $prefix ?>-credit-none">بدون اختلاف قیمت</label>
            </div>
          </div>
          <div class="lv-credit-amount">
            <input aria-label="مبلغ اختلاف قیمت به تومان" aria-describedby="<?= $prefix ?>-hint" data-credit-input type="text" class="form-control" id="<?= $prefix ?>-credit-amount" inputmode="numeric"
                   placeholder="مبلغ به تومان" autocomplete="off">
            <p id="<?= $prefix ?>-hint" aria-live="polite" class="lv-credit-amount__hint">مبلغ اختلاف قیمت را وارد کنید</p>
          </div>
        </div>
</fieldset>
<?php endif; ?>
