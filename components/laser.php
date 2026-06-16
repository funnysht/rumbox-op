<div class="card">
    <h3>Отчет по лазерной резке</h3>
    <p>Текущий запас картона: <strong><?php echo $storage['materials']['Картон (лист)']; ?> шт.</strong></p>
    <form action="config.php" method="POST">
        <input type="hidden" name="action" value="produce">
        <label>Сколько комплектов коробок нарезано?</label>
        <input type="number" name="quantity" min="1" required>
        <button type="submit" class="btn">Подтвердить выпуск</button>
    </form>
</div>
