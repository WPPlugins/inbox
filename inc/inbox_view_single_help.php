<div class="wp-inbox-messages">

<div class="container nopadding">
	<div class="row">
    	

		<section class="content col-md-12 nopadding">
        	<a class="btn btn-info" href="<?php echo get_permalink($wp_inbox_pages['Inbox']); ?>"><?php _e('Back', 'inbox'); ?></a>
			<h1><?php echo $dept_name; ?></h1>
			<div class="col-md-12">
				<div class="panel panel-default">
					<div class="panel-body">
						
						<div class="table-container">
							<table class="table table-filter tl-messages thread">
								<tbody>
<?php				
				if(!empty($ms)){
					$photo1 = get_avatar_url( get_current_user_id() );
					$photo2 = '';
					//pree(end($ms));
					foreach($ms as $msg){
						
						
						
						list($str, $user_id, $time) = $msg;
						$str = (is_array($str)?array_filter($str, 'strlen'):array($str));
						
						
						$str = implode(', ', $str);						
						
						if($str!=''){
							
							//pree($user_id);
							//pree($dept_id);
							$me = false;
							
							if($user_id==$dept_id){
								$display_name = $dept_name;
								$me = !empty($depts);
								
								
							}else{
								$display_name = (isset($sender->display_name)?$sender->display_name:'');
								$me = ($user_id==get_current_user_id());
								
							}
					
					
							
							if(!$me)
							$photo2 = ($photo2==''?get_avatar_url($user_id):$photo2);
							
							
							
							
							
	?>
	
    
                    <tr data-status="pendiente" class="<?php echo (is_admin()?'':($me?'':'selected')); ?>" style="">

                        <td colspan="3">
                            <div class="media">
                                <a class="pull-left">
                                    <img src="<?php echo ($me?$photo1:$photo2); ?>" class="media-photo" />
                                </a>
                                <div class="media-bodi">
                                    <span class="media-meta pull-right"><?php echo wp_inbox_date($time); ?></span>
                                    <h4 class="title" title="<?php echo $dept_desc; ?>">
                                       <?php echo ($me?'Me: ':$display_name.': '); ?>
                                        <span class="pull-right pendiente hide">(Pendiente)</span>
                                    </h4>
                                    <p class="summary"><?php echo $str; ?></p>
                                </div>
                            </div>
                        </td>
                    </tr>    

	<?php
						}
					}
				}
	?>
            
                
                
                <!-- <tr><td colspan="3"><?php 
				
				if(!is_admin()){
					//pree($sender_id);
					if($umeta_results->user_id==get_current_user_id()){
						
						wp_help_message_box($dept_id, $umeta_results->user_id); 
					
					}else{
						//DEPARTMENT VIEW
					
						wp_help_message_box($umeta_results->user_id, $dept_id); 
						
					}
				}
				
				?></td></tr> -->
			
			
	
    						
									
									
									
									
								</tbody>
							</table>
						</div>
					</div>

					<div class="panel-footer">

					<?php 
				
				if(!is_admin()){
					//pree($sender_id);
					if($umeta_results->user_id==get_current_user_id()){
						
						wp_help_message_box($dept_id, $umeta_results->user_id); 
					
					}else{
						//DEPARTMENT VIEW
					
						wp_help_message_box($umeta_results->user_id, $dept_id); 
						
					}
				}
				
				?>

					</div>


				</div>
				
			</div>
		</section>
		
	</div>
</div>

</div>
<style type="text/css">

</style>