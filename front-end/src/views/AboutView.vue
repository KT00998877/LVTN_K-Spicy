<script setup lang="ts">
import NavbarHome from '@/components/home/NavbarHome.vue'
import FooterHome from '@/components/home/FooterHome.vue'
import UiButton from '@/components/ui/UiButton.vue'
</script>

<template>
  <div class="about-page">
    <NavbarHome />
    <main>
      <section class="about-hero" aria-labelledby="about-title">
        <div class="about-shell about-hero__content">
          <span class="eyebrow eyebrow--inverse">Câu chuyện K-SPICY</span>
          <h1 id="about-title">Một bữa ăn ngon bắt đầu từ cảm giác <em>muốn ở lại.</em></h1>
          <p>Hương vị Hàn Quốc, nhịp sống Việt Nam và một chiếc bàn luôn sẵn chỗ cho những cuộc gặp gỡ đáng nhớ.</p>
          <div class="about-actions">
            <UiButton as="router-link" to="/thuc-don" variant="primary" size="lg">Khám phá thực đơn</UiButton>
            <UiButton as="router-link" to="/dat-ban" variant="outline-white" size="lg">Đặt bàn tại K-SPICY</UiButton>
          </div>
        </div>
        <span class="about-hero__caption">K-SPICY · Vị cay làm nên câu chuyện</span>
      </section>

      <nav class="about-index" aria-label="Khám phá câu chuyện K-SPICY">
        <div class="about-shell about-index__inner">
          <span>Khám phá câu chuyện</span>
          <a href="#cau-chuyen">Khởi nguồn</a><a href="#mon-an">Món ăn</a>
          <a href="#khong-gian">Không gian</a><a href="#loi-moi">Lời mời</a>
        </div>
      </nav>

      <section id="cau-chuyen" class="about-section" aria-labelledby="story-title">
        <div class="about-shell about-intro">
          <div><span class="eyebrow">01 / Khởi nguồn</span><h2 id="story-title">Có những cuộc gặp bắt đầu từ một bát mì cay.</h2></div>
          <div class="about-prose">
            <p class="lead">K-SPICY ra đời từ sự yêu thích dành cho những món ăn Hàn Quốc gần gũi, đậm đà và đầy sức sống.</p>
            <p>Chúng tôi tin rằng một bữa ăn ngon có thể khiến ngày thường trở nên đáng nhớ. Đó có thể là buổi trưa tự thưởng sau giờ làm, một cuộc hẹn ngẫu hứng, hay tối cuối tuần cả nhóm quây quần bên nồi mì nóng.</p>
            <p>Vì thế, K-SPICY chọn kể câu chuyện của mình bằng món ăn dễ chia sẻ và một không gian khiến mọi người muốn ngồi thêm một chút. Từ cách chọn độ cay đến lúc món được đặt lên bàn, trải nghiệm ấy luôn bắt đầu bằng sở thích của chính bạn.</p>
          </div>
        </div>
      </section>

      <section id="mon-an" class="about-section about-food" aria-labelledby="food-title">
        <div class="about-shell">
          <div class="about-heading"><span class="eyebrow">02 / Hương vị</span><h2 id="food-title">Cay theo cách của bạn. Ngon theo cách của K-SPICY.</h2><p>Thực đơn lấy mì cay làm điểm hẹn, rồi mở ra nhiều lựa chọn cho mỗi khẩu vị và mỗi dịp gặp gỡ.</p></div>
          <div class="about-food__feature">
            <figure class="about-photo"><img src="/images/home/mi-cay-demo.png" alt="Bát mì cay K-SPICY với nước dùng và nhiều món ăn kèm" loading="lazy" decoding="async" /><figcaption>Mì cay · Món ăn gắn với tên gọi K-SPICY</figcaption></figure>
            <div class="about-prose"><span class="eyebrow">Món đặc trưng</span><h3>Một bát mì, nhiều cách thưởng thức.</h3><p>Điều thú vị của mì cay không nằm ở việc ai ăn cay giỏi hơn. Bạn có thể bắt đầu thật nhẹ, tăng dần cấp độ, rồi chọn topping theo đúng món mình thích. Mỗi lần gọi món lại là một phiên bản khác của bát mì quen thuộc.</p><p>Nước dùng nóng, sợi mì và phần topping tạo nên cảm giác trọn vẹn ngay từ muỗng đầu tiên. Vị cay làm bữa ăn rộn ràng hơn, nhưng hương vị vẫn là điều khiến bạn muốn quay lại.</p><router-link class="about-link" to="/thuc-don">Xem các món mì cay <span aria-hidden="true">↗</span></router-link></div>
          </div>
          <div class="about-food__more">
            <article class="about-food-card"><img src="/images/home/kimbap-demo.png" alt="Kimbap trong thực đơn K-SPICY" loading="lazy" decoding="async" /><div><span class="eyebrow">Ăn cùng nhau</span><h3>Thêm một món để bàn ăn vui hơn</h3><p>Bên cạnh mì cay, những món ăn kèm gợi cảm hứng Hàn Quốc giúp cuộc hẹn có thêm hương vị để chia sẻ.</p></div></article>
            <article class="about-food-card"><img src="/images/home/thuc-uong-demo.png" alt="Thức uống dùng cùng bữa ăn tại K-SPICY" loading="lazy" decoding="async" /><div><span class="eyebrow">Trọn bữa</span><h3>Một ngụm mát, một câu chuyện mới</h3><p>Chọn thức uống yêu thích, gọi thêm món cho cả nhóm và dành thời gian thưởng thức bữa ăn theo nhịp của mình.</p></div></article>
          </div>
        </div>
      </section>

      <section class="about-section about-quote" aria-label="Tinh thần của K-SPICY"><div class="about-shell"><span class="eyebrow eyebrow--inverse">Điều chúng tôi trân trọng</span><blockquote>“Một món ăn được nhớ đến không chỉ vì vị ngon, mà còn vì những người đã cùng ta thưởng thức.”</blockquote><p>K-SPICY mong mỗi lần ghé quán đều có một khoảnh khắc như thế.</p></div></section>

      <section id="khong-gian" class="about-section" aria-labelledby="space-title"><div class="about-shell about-space">
        <div class="about-prose"><span class="eyebrow">03 / Không gian & con người</span><h2 id="space-title">Một nơi để ngồi xuống và thật sự tận hưởng.</h2><p>Tại K-SPICY, bữa ăn không cần vội. Chúng tôi yêu bầu không khí ấm áp của một chiếc bàn đầy món ngon, tiếng trò chuyện nối tiếp và cảm giác dễ chịu khi ai cũng tìm được lựa chọn hợp mình.</p><p>Bạn có thể ghé một mình để có khoảng nghỉ giữa ngày, hẹn bạn bè cho một bữa tối rôm rả hoặc cùng gia đình thưởng thức những món quen theo cách mới. Mỗi dịp đều xứng đáng được đón tiếp chu đáo.</p><p>Từ lời gợi ý cấp cay đến việc chọn món cho cả nhóm, đội ngũ K-SPICY luôn sẵn lòng hỗ trợ để bữa ăn của bạn thuận tiện và thoải mái hơn.</p></div>
        <figure class="about-photo about-photo--space"><img src="/images/home/table-card.webp" alt="Bàn ăn được chuẩn bị cho một buổi gặp gỡ tại nhà hàng" loading="lazy" decoding="async" /><figcaption>Gặp nhau, ăn ngon và dành thêm thời gian cho nhau.</figcaption></figure>
      </div></section>

      <section class="about-section about-values" aria-labelledby="values-title"><div class="about-shell"><div class="about-heading"><span class="eyebrow">04 / Tinh thần phục vụ</span><h2 id="values-title">Những điều nhỏ tạo nên một bữa ăn đáng nhớ.</h2></div><div class="about-values__grid">
        <article><span>01</span><h3>Vị ngon có chủ đích</h3><p>Món ăn cần hài hòa từ hương vị đến cách thưởng thức. Chúng tôi muốn mỗi lựa chọn trong thực đơn đều có lý do để bạn yêu thích.</p></article>
        <article><span>02</span><h3>Tự do chọn khẩu vị</h3><p>Bạn là người quyết định bữa ăn của mình: chọn độ cay phù hợp, thêm topping yêu thích và kết hợp món theo cách thấy ngon nhất.</p></article>
        <article><span>03</span><h3>Sự gần gũi trong phục vụ</h3><p>Một lời chào, một gợi ý đúng lúc hay sự chú ý đến điều bạn cần có thể khiến trải nghiệm tại bàn khác đi rất nhiều.</p></article>
      </div></div></section>

      <section id="loi-moi" class="about-section about-invite" aria-labelledby="invite-title"><div class="about-shell"><span class="eyebrow eyebrow--inverse">Hẹn gặp tại K-SPICY</span><h2 id="invite-title">Bữa ăn tiếp theo, để chúng tôi chuẩn bị cùng bạn.</h2><p>Chọn một món đang muốn ăn, rủ người muốn gặp và dành cho mình một khoảng thời gian thật ngon.</p><div class="about-actions"><UiButton as="router-link" to="/thuc-don" variant="primary" size="lg">Khám phá thực đơn</UiButton><UiButton as="router-link" to="/dat-ban" variant="outline-white" size="lg">Đặt bàn ngay</UiButton></div></div></section>
    </main>
    <FooterHome />
  </div>
</template>

<style scoped>
.about-page{background:var(--color-background);color:var(--color-text)}
.about-shell{width:min(100%,1280px);margin-inline:auto;padding-inline:clamp(20px,4vw,56px)}
.about-section{padding-block:clamp(72px,8vw,128px);scroll-margin-top:calc(var(--navbar-height,80px) + 24px)}
.eyebrow{display:inline-block;margin-bottom:22px;color:var(--color-brand-ink);font-size:.78rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
.eyebrow--inverse{color:#ffd8ce}
.about-hero{position:relative;isolation:isolate;display:grid;align-items:center;min-height:min(760px,calc(100svh - var(--navbar-height,80px)));margin-top:var(--navbar-height);overflow:hidden;background:#2c1014 url('/images/home/mi-cay-demo.png') center 45%/cover no-repeat;color:#fff9f7}
.about-hero:before{content:'';position:absolute;inset:0;z-index:-1;background:linear-gradient(90deg,#260e13 0%,rgba(38,14,19,.92) 40%,rgba(38,14,19,.48) 100%)}
.about-hero__content{width:100%;padding-block:72px 96px}
.about-hero h1{max-width:17ch;margin:0 0 24px;font:800 clamp(2.8rem,5.3vw,5.5rem)/1.13 var(--font-display);letter-spacing:-.045em;text-wrap:balance}
.about-hero h1 em{color:#ffb8ab;font-style:normal}
.about-hero p{max-width:53ch;margin:0;color:#f5d6d2;font-size:clamp(1rem,1.55vw,1.2rem);line-height:1.7}
.about-actions{display:flex;flex-wrap:wrap;gap:14px;margin-top:34px}
.about-hero__caption{position:absolute;right:clamp(20px,4vw,56px);bottom:28px;color:#f5d6d2;font-size:.78rem;letter-spacing:.08em}
.about-index{border-block:1px solid var(--color-border);background:var(--color-surface)}
.about-index__inner{display:flex;align-items:center;flex-wrap:wrap;gap:14px clamp(16px,3vw,38px);padding-block:18px}
.about-index span{margin-right:auto;color:var(--color-text-muted);font-size:.78rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase}
.about-index a{color:var(--color-text);font-size:.9rem;font-weight:650;text-decoration:none}
.about-index a:hover,.about-link:hover{color:var(--color-brand-action)}
.about-index a:focus-visible,.about-link:focus-visible{outline:2px solid var(--color-brand-action);outline-offset:5px}
.about-intro{display:grid;grid-template-columns:.9fr 1fr;gap:clamp(32px,7vw,120px)}
.about-page h2{margin:0;color:var(--color-text);font:800 clamp(2rem,3.6vw,3.9rem)/1.18 var(--font-display);letter-spacing:-.035em;text-wrap:balance}
.about-prose p,.about-heading p{max-width:68ch;margin:0 0 20px;color:var(--color-text-muted);font-size:clamp(1rem,1.2vw,1.1rem);line-height:1.8}
.about-prose p:last-child{margin-bottom:0}.about-prose .lead{color:var(--color-text);font-size:clamp(1.2rem,1.7vw,1.5rem);line-height:1.55;font-weight:650}
.about-food{background:var(--color-background-alt);border-block:1px solid var(--color-border)}
.about-heading{max-width:770px;margin-bottom:clamp(36px,5vw,70px)}.about-heading h2{margin-bottom:20px}
.about-food__feature{display:grid;grid-template-columns:1.06fr .94fr;gap:clamp(36px,6vw,88px);align-items:center}
.about-photo{margin:0}.about-photo img{display:block;width:100%;aspect-ratio:5/4;object-fit:cover;border-radius:4px}.about-photo figcaption{margin-top:12px;color:var(--color-text-muted);font-size:.82rem}
.about-food__feature h3{max-width:15ch;margin:0 0 24px;color:var(--color-text);font:750 clamp(1.7rem,2.7vw,2.8rem)/1.22 var(--font-display);letter-spacing:-.03em}
.about-link{display:inline-flex;gap:12px;margin-top:12px;color:var(--color-brand-ink);font-weight:750;text-decoration-thickness:1px;text-underline-offset:5px}
.about-food__more{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:24px;margin-top:clamp(48px,6vw,84px)}
.about-food-card{display:grid;grid-template-columns:minmax(130px,40%) 1fr;gap:24px;align-items:center;padding-block:24px;border-top:1px solid var(--color-border)}
.about-food-card img{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:4px}.about-food-card .eyebrow{margin-bottom:12px}.about-food-card h3{margin:0 0 10px;color:var(--color-text);font:750 clamp(1.15rem,1.6vw,1.5rem)/1.3 var(--font-display)}.about-food-card p{margin:0;color:var(--color-text-muted);font-size:.92rem;line-height:1.65}
.about-quote{background:#5e0f18;color:#fff9f7;text-align:center}.about-quote blockquote{max-width:22ch;margin:0 auto 28px;font:750 clamp(2rem,4vw,4.1rem)/1.3 var(--font-display);letter-spacing:-.035em;text-wrap:balance}.about-quote p{margin:0;color:#ffd8ce}
.about-space{display:grid;grid-template-columns:1fr 1fr;gap:clamp(36px,7vw,100px);align-items:center}.about-space h2{margin-bottom:30px}.about-photo--space img{aspect-ratio:4/5}
.about-values{background:var(--color-brand-soft);border-block:1px solid var(--color-border)}.about-values__grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:clamp(24px,4vw,60px)}.about-values__grid article{padding-top:24px;border-top:2px solid var(--color-brand-action)}.about-values__grid article>span{display:block;margin-bottom:52px;color:var(--color-brand-ink);font:800 2rem/1 var(--font-display)}.about-values__grid h3{margin:0 0 14px;color:var(--color-text);font:750 1.45rem/1.3 var(--font-display)}.about-values__grid p{max-width:34ch;margin:0;color:var(--color-text-muted);line-height:1.75}
.about-invite{background:#2c1014;color:#fff9f7;text-align:center}.about-invite .about-shell{max-width:900px}.about-invite h2{color:#fff9f7}.about-invite p{max-width:58ch;margin:24px auto 0;color:#f5d6d2;font-size:1.1rem;line-height:1.75}.about-invite .about-actions{justify-content:center}
@media(max-width:900px){.about-intro,.about-food__feature,.about-space{grid-template-columns:1fr}.about-food__more{grid-template-columns:1fr}.about-space .about-photo{max-width:680px}}
@media(max-width:640px){.about-hero{margin-top:var(--navbar-height-mobile);min-height:min(700px,calc(100svh - var(--navbar-height-mobile)))}.about-hero:before{background:linear-gradient(90deg,rgba(38,14,19,.96),rgba(38,14,19,.7))}.about-hero__content{padding-block:72px 104px}.about-hero h1{font-size:clamp(2.5rem,10vw,3.5rem)}.about-hero__caption{left:20px;right:auto;bottom:20px}.about-actions{align-items:stretch;flex-direction:column}.about-index span{flex-basis:100%}.about-food-card{grid-template-columns:120px 1fr;gap:18px}.about-values__grid{grid-template-columns:1fr;gap:32px}.about-values__grid article>span{margin-bottom:24px}.about-section{scroll-margin-top:calc(var(--navbar-height-mobile) + 16px)}}
@media(max-width:420px){.about-food-card{grid-template-columns:1fr}.about-food-card img{aspect-ratio:16/9}}
</style>
