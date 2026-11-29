<?php
$plans = array(
    'HUWKVKPWAQPH2' => array(__('1 Month'), 80, __('Short-term access for a focused form-building cycle.')),
    '7ZD6TR45T67JL' => array(__('3 Months'), 220, __('Time to build and refine several forms.')),
    'CYH6VJZ5E4CYN' => array(__('6 Months'), 400, __('Extended access for a phased module rollout.')),
    'AAHKYH69UMYTL' => array(__('12 Months'), 750, __('A full year of form creation and modification access.')),
);
// Keep PayPal checkout forms outside the enclosing builder form.
$this->append('formBuilderCheckout');
foreach ($plans as $planId => $plan) {
    ?>
    <form id="form-builder-checkout-<?php echo h($planId); ?>"
          action="https://www.paypal.com/ncp/payment/<?php echo h($planId); ?>"
          method="post" target="_blank" rel="noopener"></form>
    <?php
}
$this->end();
?>
<style>
    .fi-builder-pricing { background: #f5f7fa; border-radius: 8px; margin: 16px 0; padding: 20px; }
    .fi-builder-pricing h2 { margin: 0 0 18px; }
    .fi-builder-pricing .fi-eyebrow { color: #475569; font-weight: 600; margin-bottom: 4px; }
    .fi-builder-pricing .fi-plan-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr));
        gap: 12px;
    }
    .fi-builder-pricing .fi-plan-card {
        display: flex;
        flex-direction: column;
        background: #fff;
        border: 1px solid #d6dee7;
        border-radius: 6px;
        padding: 16px;
    }
    .fi-builder-pricing .fi-plan-card.is-featured { border-color: #356893; }
    .fi-builder-pricing .fi-plan-card h3 { font-size: 18px; margin: 0 0 6px; }
    .fi-builder-pricing .fi-price { font-size: 22px; font-weight: 700; margin-bottom: 6px; }
    .fi-builder-pricing .fi-checkout { display: grid; gap: 6px; justify-items: center; margin-top: auto; }
    .fi-builder-pricing .fi-buy {
        background: #ffd140;
        border: 0;
        border-radius: 4px;
        color: #000;
        font-weight: 700;
        min-height: 42px;
        width: 100%;
    }
    .fi-builder-pricing .fi-payment-methods { max-width: 100%; }
    .fi-builder-pricing .fi-paypal-credit { font-size: 12px; }
    .fi-builder-pricing .fi-paypal-credit img { height: 14px; vertical-align: middle; }
</style>
<section class="fi-section fi-soft fi-builder-pricing" aria-labelledby="form-builder-pricing-title">
    <div class="fi-wrap">
        <header class="fi-section-head">
            <p class="fi-eyebrow"><?php echo h(__('Form Builder pricing')); ?></p>
            <h2 id="form-builder-pricing-title"><?php echo h(__('Choose the access period you need')); ?></h2>
        </header>
        <div class="fi-plan-grid fi-four">
            <?php foreach ($plans as $planId => $plan) { ?>
                <article class="fi-plan-card<?php echo $plan[1] === 750 ? ' is-featured' : ''; ?>">
                    <h3><?php echo h($plan[0]); ?></h3>
                    <div class="fi-price"><?php echo h(__('USD %s', $plan[1])); ?></div>
                    <p><?php echo h($plan[2]); ?></p>
                    <div class="fi-checkout">
                        <button class="fi-buy" type="submit" form="form-builder-checkout-<?php echo h($planId); ?>"
                                aria-label="<?php echo h(__('Buy Now (%s)', $plan[0])); ?>"><?php echo h(__('Buy Now')); ?></button>
                        <img class="fi-payment-methods" src="https://www.paypalobjects.com/images/Debit_Credit_APM.svg"
                             alt="<?php echo h(__('Debit and credit cards')); ?>">
                        <span class="fi-paypal-credit"><?php echo h(__('Powered by')); ?>
                            <img src="https://www.paypalobjects.com/paypal-ui/logos/svg/paypal-wordmark-color.svg" alt="PayPal">
                        </span>
                    </div>
                </article>
            <?php } ?>
        </div>
    </div>
</section>
